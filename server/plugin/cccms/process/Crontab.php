<?php

declare(strict_types=1);

namespace plugin\cccms\process;

use plugin\cccms\app\job\CrontabRunJob;
use plugin\cccms\support\CronMatcher;
use plugin\cccms\support\CrontabRunner;
use plugin\cccms\support\JobQueue;
use plugin\cccms\support\SoftDelete;
use plugin\cccms\support\TickGuard;
use support\Log;
use think\facade\Db;
use Throwable;
use Workerman\Timer;
use Workerman\Worker;

/**
 * 定时任务调度进程：**只负责「什么时候跑」**。
 *
 * 每秒 tick 一次，按六段表达式判断到期，`markAndCheckHit` 按秒去重后执行。
 * 除了「此刻匹配」，还会看 `next_run_time` 是否已经过去以**补跑**漏掉的调度
 * （进程重启 / 长任务占住 tick / 机器休眠），见 `dueSlot()`。
 * 失败重试**不在本进程**：它是一次「替我再跑一遍」的事件，由 `CrontabRetryJob`
 * 延迟投递到作业队列（`process/Queue`），到期即被消费。分开的理由：
 *   - 长任务会顺延后续 tick，重试跟着一起被拖后（旧实现：`sys_crontab_retry` 扫表）；
 *   - 重试失败没有可见性：作业表有 attempts / last_error / 死信，能查、能手工重试。
 *
 * 重叠保护 / 超时判定在 `CrontabRunner::execute()` 里（基于任务表的运行锁）。
 * 不做「注册式」调度，因此增删改任务无需 reload 进程。
 *
 * 任务默认在本进程内**串行**执行，某个任务跑很久会顺延后续 tick。
 * 因此表上有 `long_running` 开关：标记过的任务在 tick 里只**投递作业**
 * （{@see CrontabRunJob}），执行体交给 `job_queue` 进程，tick 立刻回到 1 秒。
 * 两种跑法走的都是 `CrontabRunner::execute()`，锁 / 超时 / 身份语义完全一致。
 *
 * 自定义进程仅在 Linux/macOS 下启动（Windows 不支持）。
 *
 * @data-scope-ignore 调度进程是平台级执行体，必须一次读出全部租户的到期任务，再由 CrontabRunner 按任务属主租户 runAs 执行；按租户过滤会让其它租户的任务永不触发
 */
class Crontab
{
    /** 补跑最大追溯窗口（秒）：更旧的 `next_run_time` 交回正常调度，避免陈旧行在启动瞬间齐发 */
    private const CATCHUP_MAX_AGE = 7 * 86400;

    /** 「上一轮未结束，本轮不投递」的框架日志节流（秒）：每秒级任务不节流会刷爆日志 */
    private const BUSY_LOG_INTERVAL = 60;

    /** @var array<int,int> 任务 id => 上次写「上一轮未结束」日志的时间 */
    private static array $lastBusyLog = [];

    public function onWorkerStart(Worker $worker): void
    {
        Timer::add(1, function () {
            $this->tick();
        });
    }

    /**
     * 一拍：先写心跳，再跑到期任务。
     *
     * 整拍包在 `TickGuard` 里：心跳直接打库，库不可用时会抛到 Workerman 并被当成
     * 致命错误，进程被反复重启、同一条错误刷满日志。任务加载本身已有自己的
     * try/catch（`processCron()`），这里护住的是它之前的心跳。
     */
    private function tick(): void
    {
        TickGuard::run('crontab', function (): void {
            $now = time();

            // 心跳：证明调度进程本身还活着。/metrics 的 cccms_crontab_heartbeat_age_seconds 读它。
            CrontabRunner::heartbeat();

            $this->processCron($now);
        });
    }

    private function processCron(int $now): void
    {
        try {
            // 已进回收站的任务不再调度
            $tasks = SoftDelete::apply(Db::name('crontab'))->where('status', 1)->select()->toArray();
        } catch (Throwable $e) {
            Log::error('crontab: load tasks failed: ' . $e->getMessage());

            return;
        }

        foreach ($tasks as $task) {
            $slot = self::dueSlot($task, $now);
            if ($slot === null) {
                continue;
            }

            // 同一时刻只执行一次；补跑也按「本来该跑的时刻」去重，
            // 这样多 tick / 多实例看到同一个漏跑时刻时也只会跑一次
            if (CronMatcher::markAndCheckHit((string)$task['id'], $slot)) {
                continue;
            }

            if ($slot !== $now) {
                Log::info(sprintf(
                    'crontab: catch up task "%s" (%s)，漏跑 %d 秒',
                    (string)($task['name'] ?? ''),
                    (string)($task['expression'] ?? ''),
                    $now - $slot
                ));
            }

            // 长任务：只投递作业，不在 tick 内执行。
            // 同步执行一个 3 分钟的备份会把后续 180 个 tick 全部顺延 ——
            // 「每秒一次」的任务在这 3 分钟里一次都不跑（调度没丢，但延迟看得见）。
            if ((int)($task['long_running'] ?? 0) === 1) {
                // 上一轮还持着运行锁时不再投递：投出去也只会被作业侧的 overlap 抢锁跳过，
                // 换来一条「上次执行尚未结束」的日志 + 白占队列一拍。时间轴照常推进，
                // 否则 dueSlot() 会把这拍当成欠账，反过来又触发补跑。
                if (self::busySkipped($task, $now, $slot)) {
                    continue;
                }

                self::dispatch($task, $slot);

                continue;
            }

            $result = CrontabRunner::execute($task, $now, 'cron');
            CrontabRunner::writeLog($task, $result, $now, 'cron');

            if ((int)$result['status'] === 0) {
                CrontabRunner::enqueueRetry($task, $now, 1);
            }
        }
    }

    /**
     * 长任务投递：把执行体交给作业队列，tick 立刻返回。
     *
     * 三个顺序约束：
     *   1. **先投递、后推进时间轴**：`scheduleNext()` 一执行，本轮「欠账」就清了；
     *      如果先推进再投递，投递失败就真的丢了这一轮（`dueSlot` 不再认为欠着）。
     *   2. **投递幂等靠 `unique`**：键里带「本该跑的时刻」，多实例、补跑、tick 重入
     *      都只会排一条作业（`JobQueue::push` 命中时返回既有作业 ID）。
     *   3. **重复执行由运行锁兜底**：作业侧走 `CrontabRunner::execute()`，`overlap=skip`
     *      的原子抢锁照旧生效 —— 上一轮还在跑时，这一轮的作业会被跳过并记 `status=2`。
     *
     * 投递失败时**不推进时间轴**：`dueSlot()` 下一拍仍认为这一轮欠着，而去重键
     * （`CronMatcher`，TTL 120 秒）过期后会重新投递 —— 最多晚 2 分钟，不会丢。
     *
     * @param array<string,mixed> $task
     * @param int                 $slot 本轮本该执行的时刻（补跑时是历史时刻）
     */
    private static function dispatch(array $task, int $slot): void
    {
        $id = (int)($task['id'] ?? 0);

        try {
            $jobId = JobQueue::push(
                CrontabRunJob::class,
                ['crontab_id' => $id, 'slot' => $slot],
                [
                    'queue'        => 'crontab',
                    'unique'       => 'crontab-run:' . $id . ':' . $slot,
                    'max_attempts' => 3,
                ]
            );
        } catch (Throwable $e) {
            Log::error(sprintf(
                'crontab: 长任务 "%s" 投递失败，时间轴不推进（约 2 分钟后自动重投）：%s',
                (string)($task['name'] ?? ''),
                $e->getMessage()
            ));

            return;
        }

        CrontabRunner::scheduleNext($task, $slot);
    }

    /**
     * 本次 tick 该不该跑；该跑则返回「该跑的那个时刻」（补跑时是历史时刻），不该跑返回 null。
     *
     * 只看「此刻是否匹配表达式」有一个致命缺口：进程重启、长任务占住 tick、机器休眠期间
     * 到期的任务会**永久丢失**（下次匹配可能是明天这个点）。所以再加一条：
     * `next_run_time` 已经过去 = 欠了一次，补跑一次。
     *
     * 三点约束：
     *   - **只补一次**，不补 N 次：错过 50 次也只需要把数据拉齐一次；
     *   - 补跑时刻用 `next_run_time` 而非当前时间，去重键因此稳定（多实例不会各跑一遍）；
     *   - 超过 `CATCHUP_MAX_AGE` 的视为「配置或时钟有问题」，交回正常调度，
     *     避免刚装好的库因为几条陈旧行在启动瞬间齐发。
     *
     * 补跑后 `writeLog()` 会按当前时间重算 `next_run_time`，时间轴自动恢复。
     *
     * @param array<string,mixed> $task
     */
    private static function dueSlot(array $task, int $now): ?int
    {
        $expression = (string)($task['expression'] ?? '');

        if (CronMatcher::isDue($expression, $now)) {
            return $now;
        }

        $next = strtotime((string)($task['next_run_time'] ?? '')) ?: 0;
        if ($next <= 0 || $next > $now) {
            return null;
        }

        if ($now - $next > self::CATCHUP_MAX_AGE) {
            return null;
        }

        return $next;
    }

    /**
     * 长任务投递前的重叠预检：上一轮仍在跑就只推进时间轴、不投递。
     *
     * 为什么不能交给作业侧兜底：作业侧确实会 `overlap=skip` 跳过，但那是**跑完一次
     * 数据库抢锁之后**才知道的 —— 每拍都多一条「上次执行尚未结束（已持有 N 秒）」
     * 的 status=2 日志，看起来像任务一直在跳过、没在同步。一轮比调度周期长的任务
     * （比如每 10 秒触发、单轮十几秒）日志里大半都是这种记录。
     *
     * 三种情况照旧投递：
     *   - `overlap=allow`：并发是它的显式语义，预检不能替它做决定；
     *   - 锁已过期 / 无凭证残留：只有投递出去，{@see \plugin\cccms\support\CrontabRunner::claim()}
     *     才有机会强制释放并写 `status=3` 的留痕（否则任务会被残留锁永久卡住）；
     *   - 任务行刚被改过（`running` 读到 0）：正常抢锁即可。
     *
     * @param array<string,mixed> $task 本例 tick 开始时读到的任务行
     * @param int                 $now
     * @param int                 $slot 本轮本该执行的时刻
     * @return bool true = 已跳过（调用方不要再投递）
     */
    private static function busySkipped(array $task, int $now, int $slot): bool
    {
        if (strtolower(trim((string)($task['overlap'] ?? 'skip'))) === 'allow') {
            return false;
        }

        if (!CrontabRunner::isBusy($task, $now)) {
            return false;
        }

        // 时间轴必须推进：不推进的话 dueSlot() 下一拍仍认为这一轮欠着，
        // 而 CronMatcher 的去重键（120 秒）又已经把同一时刻标成「跑过了」，
        // 结果就是这段时间里既不投递也不补跑。
        CrontabRunner::scheduleNext($task, $slot);
        self::logBusySkip($task, $now);

        return true;
    }

    /**
     * 「上一轮未结束，本轮不投递」写框架日志（按任务 60 秒节流）。
     *
     * 刻意**不写 sys_crontab_log**：那是给用户看的执行记录，这种记录不是执行结果；
     * 灌进去只会把真实的一轮挤到第二页（正是这次要修的现象）。
     *
     * @param array<string,mixed> $task
     */
    private static function logBusySkip(array $task, int $now): void
    {
        $id = (int)($task['id'] ?? 0);
        if ($now - (self::$lastBusyLog[$id] ?? 0) < self::BUSY_LOG_INTERVAL) {
            return;
        }
        self::$lastBusyLog[$id] = $now;

        Log::info(sprintf(
            'crontab: 长任务 "%s" 上一轮尚未结束，本轮不投递（overlap=skip）',
            (string)($task['name'] ?? '')
        ));
    }
}
