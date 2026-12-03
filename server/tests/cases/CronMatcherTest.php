<?php

declare(strict_types=1);

use plugin\cccms\support\CronMatcher;

return static function (): void {
    suite('CronMatcher（六段表达式）');

    test('整点匹配与不匹配', function (): void {
        $ts = mktime(3, 0, 0, 6, 15, 2026);
        ok(CronMatcher::isDue('0 0 3 * * *', (int)$ts), '03:00:00 应命中');
        ok(!CronMatcher::isDue('0 0 4 * * *', (int)$ts), '04:00:00 不该命中');
    });

    test('段数不对一律不匹配', function (): void {
        ok(!CronMatcher::isDue('0 3 * * *', time()), '五段（Linux 风格）应被拒绝');
        ok(!CronMatcher::isDue('', time()), '空表达式应被拒绝');
        ok(!CronMatcher::isDue('0 0 3 * * * *', time()), '七段应被拒绝');
    });

    test('步长、列表、区间', function (): void {
        $ts = mktime(10, 30, 0, 6, 15, 2026);
        ok(CronMatcher::isDue('0 */10 * * * *', (int)$ts), '分钟 0/10/20… 应命中 30');
        ok(CronMatcher::isDue('0 0,30 * * * *', (int)$ts), '列表 0,30 应命中 30');
        ok(!CronMatcher::isDue('0 1,31 * * * *', (int)$ts), '列表 1,31 不该命中 30');
        ok(CronMatcher::isDue('0 25-35 * * * *', (int)$ts), '区间 25-35 应命中 30');
    });

    test('日与周同时限定按 AND（与 Linux 一致，不是 OR）', function (): void {
        // 找一个「是周一但不是 20 号」的时刻，避免依赖具体日历
        $ts = null;
        for ($day = 1; $day <= 14; $day++) {
            $candidate = (int)mktime(0, 0, 0, 6, $day, 2026);
            if ((int)date('w', $candidate) === 1 && (int)date('j', $candidate) !== 20) {
                $ts = $candidate;
                break;
            }
        }
        ok($ts !== null, '前提：2026 年 6 月上旬应存在一个周一');

        ok(CronMatcher::isDue('0 0 0 * * 1', $ts), '只限周一时应命中');
        ok(!CronMatcher::isDue('0 0 0 20 * 1', $ts), '同时限定 20 号与周一时，按 AND 不该命中');
    });

    test('nextRunTime 返回准确的下一时刻', function (): void {
        $from = (int)mktime(3, 0, 1, 6, 15, 2026);
        $next = CronMatcher::nextRunTime('0 0 4 * * *', $from);
        same((int)mktime(4, 0, 0, 6, 15, 2026), $next);
    });

    test('nextRunTime 对非法表达式返回 null', function (): void {
        same(null, CronMatcher::nextRunTime('not a cron', time()));
        same(null, CronMatcher::nextRunTime('0 0 3 * *', time()));
    });

    test('补跑判定：到点照常跑，欠下的补一次，过旧的不补', function (): void {
        $method = new ReflectionMethod(plugin\cccms\process\Crontab::class, 'dueSlot');
        $method->setAccessible(true);
        $process = new plugin\cccms\process\Crontab();

        // 基线：取一个「表达式能命中」的时刻，避免依赖当前时间
        $now = (int)mktime(10, 0, 0, 6, 15, 2026);
        ok(CronMatcher::isDue('0 0 10 * * *', $now), '前置条件：10:00:00 命中表达式');

        // 1) 正常到点
        same($now, $method->invoke($process, ['expression' => '0 0 10 * * *', 'next_run_time' => null], $now), '到点就该跑');

        // 2) 欠了一次（进程重启 / 长任务占 tick）：按「本该跑的时刻」补跑，不是当前时间
        $due = date('Y-m-d H:i:s', $now - 3600);
        same(
            $now - 3600,
            $method->invoke($process, ['expression' => '0 30 3 * * *', 'next_run_time' => $due], $now),
            'next_run_time 已过去就该补跑，且用历史时刻去重'
        );

        // 3) 还没到点
        same(null, $method->invoke($process, ['expression' => '0 30 3 * * *', 'next_run_time' => date('Y-m-d H:i:s', $now + 600)], $now), '未来时刻不该提前跑');

        // 4) 过旧的 next_run_time（超过 7 天）不补：避免陈旧行在启动瞬间齐发
        same(null, $method->invoke($process, ['expression' => '0 30 3 * * *', 'next_run_time' => date('Y-m-d H:i:s', $now - 30 * 86400)], $now), '超过 7 天的不补');

        // 5) 从未跑过（next_run_time 为 null）不补
        same(null, $method->invoke($process, ['expression' => '0 30 3 * * *', 'next_run_time' => null], $now), '没有 next_run_time 时不补');
    });

    test('markAndCheckHit 同一秒只命中一次', function (): void {
        $ts = 1800000000;
        // 去重键现在落在 Redis（跨进程可见），固定 key 会被上一轮测试的残留键污染 ——
        // 每次都换随机后缀，保证「首次」真的是首次
        $key = 'unit-test-task-' . bin2hex(random_bytes(6));

        same(false, CronMatcher::markAndCheckHit($key, $ts), '首次应返回「未执行过」');
        same(true, CronMatcher::markAndCheckHit($key, $ts), '同秒第二次应返回「已执行过」');
        same(false, CronMatcher::markAndCheckHit($key, $ts + 1), '下一秒应重新放行');
    });
};
