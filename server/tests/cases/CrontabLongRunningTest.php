<?php

declare(strict_types=1);

use plugin\cccms\support\input\CrontabSaveInput;
use plugin\cccms\support\input\CrontabUpdateInput;
use Webman\Http\Request;

/**
 * 定时任务「长任务异步执行」（§3.1 工程债务）。
 *
 * 风险不在功能本身，而在**调度语义被改坏**：
 *   - 时间轴推进放错位置 → 要么每拍重复投递，要么这一轮彻底丢掉；
 *   - 执行入口换掉 → 运行锁 / 超时 / 租户身份跟着失效（同一任务手动与定时看到不同数据）；
 *   - 日志来源不区分 → 出问题时看不出这一轮到底在调度进程还是队列进程里跑的。
 *
 * 只做源码契约与 DTO 校验（不连库、不启进程）。
 */
return static function (): void {
    $pluginDir = dirname(__DIR__, 2) . '/plugin/cccms';
    $repoRoot  = dirname($pluginDir, 3);
    $read      = static fn (string $path): string => (string)file_get_contents($path);

    /** 按真实表单体构造请求，走 `$request->post()` 的解析路径（而不是直接喂数组给 fromArray） */
    $formRequest = static function (array $data, string $path = '/v1/crontab'): Request {
        $body = http_build_query($data);

        return new Request(
            'POST ' . $path . " HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body
        );
    };

    suite('定时任务·长任务异步执行');

    test('结构：表上有 long_running 与配套 CHECK（建表脚本即唯一来源）', function () use ($pluginDir, $read): void {
        $schema = $read($pluginDir . '/db/schema.sql');
        contains('`long_running`   tinyint', $schema, 'schema.sql 必须有该列');
        contains(
            'CONSTRAINT `ck_crontab_long_running` CHECK (`long_running` IN (0, 1))',
            $schema,
            '与新加的两条 CHECK 同姿势：非法值在库层就拒绝'
        );
    });

    test('调度：long_running 走投递分支，同步分支原样保留', function () use ($pluginDir, $read): void {
        $source = $read($pluginDir . '/process/Crontab.php');

        contains("\$task['long_running'] ?? 0", $source, '按任务开关分叉');
        contains('self::dispatch($task, $slot)', $source, '长任务只投递，不在 tick 内执行');
        contains("CrontabRunner::execute(\$task, \$now, 'cron')", $source, '同步任务仍走同一入口');

        // 投递必须在推进时间轴之前：先推进再投递，一旦投递失败这一轮就真丢了
        $start = strpos($source, 'private static function dispatch');
        ok($start !== false, '找不到 dispatch()');
        $body = substr($source, (int)$start, strpos($source, 'private static function dueSlot') - (int)$start);
        ok($body !== '', 'dispatch() 方法体截取失败');

        $pushAt = strpos($body, 'JobQueue::push');
        $nextAt = strpos($body, 'CrontabRunner::scheduleNext');
        ok($pushAt !== false, 'dispatch() 要投递作业');
        ok($nextAt !== false, 'dispatch() 要推进调度时间轴');
        ok($pushAt < $nextAt, '先投递、后推进时间轴：反过来投递失败会丢一轮');
        contains('unique', $body, '投递必须幂等（uniq 键带「本该跑的时刻」，多实例只排一条）');
    });

    test('长任务：上一轮未结束时不再投递（不写注定跳过的日志）', function () use ($pluginDir, $read): void {
        $source = $read($pluginDir . '/process/Crontab.php');

        contains('CrontabRunner::isBusy($task, $now)', $source, '投递前要先看运行锁');
        contains("=== 'allow'", $source, 'overlap=allow 是显式并发语义，预检不能拦');
        contains('CrontabRunner::scheduleNext($task, $slot)', $source, '跳过的这拍仍要推进时间轴，否则既不投递也不补跑');

        // 预检必须复用同一套卡死判定：卡死的锁要照旧投递出去，让 claim() 强制释放并留痕
        $runner = $read($pluginDir . '/support/CrontabRunner.php');
        contains('public static function isBusy', $runner, '临界判定收在 CrontabRunner，两处口径一致');
        contains('return !self::isStuck(', $runner, '卡死（超时 / 无凭证残留）不算忙');

        // 跳过只记框架日志：sys_crontab_log 是给用户看的执行记录，不该被这种记录灌满
        contains('private static function logBusySkip', $source, '跳过要节流写框架日志');
        ok(
            strpos($source, 'self::logBusySkip') !== false
            && strpos($source, 'insertLog') === false,
            '调度进程没有写任务日志的入口，跳过记录只能走框架日志'
        );
    });

    test('时间轴：scheduleNext 只推进时间，且切到任务属主租户', function () use ($pluginDir, $read): void {
        $source = $read($pluginDir . '/support/CrontabRunner.php');

        contains('public static function scheduleNext', $source, '投递路径需要一个只推进时间轴的入口');
        contains('self::asOwner($task, static function () use ($task, $slot): void', $source, 'sys_crontab 参与租户隔离，更新必须用任务属主身份');
        contains("'last_run_time' => date('Y-m-d H:i:s', \$slot)", $source, '时间轴按「本该跑的时刻」推进（补跑时是历史时刻）');
    });

    test('作业：走同一个执行入口，日志标 queue（不重复推进时间轴）', function () use ($pluginDir, $read): void {
        $job = $read($pluginDir . '/app/job/CrontabRunJob.php');

        contains('implements JobHandler', $job, '必须是作业处理器');
        contains("CrontabRunner::execute(\$task, \$now, 'queue')", $job, '运行锁 / 超时 / 租户身份全部复用 execute()');
        contains("CrontabRunner::writeLog(\$task, \$result, \$now, 'queue')", $job, '日志来源标 queue，才看得出这一轮在队列里跑的');
        contains('CrontabRunner::findEnabled($id)', $job, '排队期间被停用 / 删除的任务要作废');
        contains('CrontabRunner::enqueueRetry($task, $now, 1)', $job, '失败重试语义与 cron 一致');

        // writeLogInner 只对 source=cron 推进时间轴，否则与 scheduleNext 双推
        $runner = $read($pluginDir . '/support/CrontabRunner.php');
        contains("\$source === 'cron' && !empty(\$task['id'])", $runner, '只有 cron 来源推进时间轴（queue 由调度侧推）');
    });

    test('入参：long_running 只认 0 / 1（DTO 与 Logic 双重校验）', function () use ($formRequest): void {
        $base = ['name' => '备份', 'expression' => '0 0 2 * * *', 'target' => 'App\\Task\\CleanLog'];

        $input = CrontabSaveInput::fromRequest($formRequest($base + ['long_running' => '1']));
        same(1, $input->toArray()['long_running'] ?? null);

        $input = CrontabSaveInput::fromRequest($formRequest($base + ['long_running' => '0']));
        same(0, $input->toArray()['long_running'] ?? null);

        $input = CrontabUpdateInput::fromRequest(
            $formRequest(['id' => '3'] + $base + ['long_running' => '1'], '/v1/crontab/3')
        );
        same(1, $input->toArray()['long_running'] ?? null);

        // 未提交时不落键：编辑是部分更新，不能把没提交的字段覆盖成 0
        $input = CrontabSaveInput::fromRequest($formRequest($base));
        ok(!array_key_exists('long_running', $input->toArray()), '未提交时不下发，交给库默认值');

        $reject = static function (array $payload) use ($formRequest): bool {
            try {
                CrontabSaveInput::fromRequest($formRequest($payload));

                return false;
            } catch (Throwable) {
                return true;
            }
        };
        ok($reject($base + ['long_running' => 'true']), '"true" 必须拒（MySQL 会静默转成 0）');
        ok($reject($base + ['long_running' => '2']), '越界值必须拒');
    });

    test('前端：表单开关 + 日志来源 queue 有中文/英文文案', function () use ($repoRoot, $read): void {
        $ts = $read($repoRoot . '/frontend/src/api/crontab.ts');
        contains('long_running: number', $ts, '列表行要带该字段，表单才知道回填');

        $page = $read($repoRoot . '/frontend/src/pages/cccms/crontab/index.vue');
        contains('long_running: 0', $page, '新增时默认同步执行（保守）');
        contains("queue: 'cccms.crontab.sourceQueue'", $page, '日志来源要能显示「队列」');

        foreach (['zh-CN', 'en-US'] as $locale) {
            $lang = $read($repoRoot . '/frontend/src/locales/' . $locale . '/cccms/crontab.ts');
            contains('longRunningLabel:', $lang, $locale . ' 缺表单标签');
            contains('longRunningTip:', $lang, $locale . ' 缺说明文案');
            contains('sourceQueue:', $lang, $locale . ' 缺日志来源文案');
        }
    });
};
