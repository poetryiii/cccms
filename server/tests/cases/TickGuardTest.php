<?php

declare(strict_types=1);

use plugin\cccms\support\TickGuard;

/**
 * 常驻进程 tick 的保护壳。
 *
 * 为什么值得单独钉住：这段逻辑的全部价值就是「异常不许冒到事件循环」。
 * 一旦有人把它改成 `catch (Exception)` 或干脆去掉 try，症状会很吓人 ——
 * 库抖一下，队列 / 调度进程被 Workerman 反复重启，日志刷屏且抢着轮转同一个文件。
 */
return static function (): void {
    suite('常驻进程 tick 保护');

    test('正常完成：返回 true 且只执行一次', function (): void {
        TickGuard::reset();

        $runs = 0;
        $ok   = TickGuard::run('unit', static function () use (&$runs): void {
            $runs++;
        });

        same(true, $ok, '无异常时返回 true');
        same(1, $runs, '回调只执行一次');
        same(0, TickGuard::warnedAt('unit'), '成功时不记告警时间');
    });

    test('回调抛错（含 Error，不只是 Exception）：就地吞掉并返回 false', function (): void {
        TickGuard::reset();

        $ok = TickGuard::run('unit', static function (): void {
            throw new Error('模拟依赖不可用');
        });

        same(false, $ok, '异常时必须返回 false（调用方据此跳过本拍）');
        ok(TickGuard::warnedAt('unit') > 0, '要记下告警时间，用于节流');
    });

    test('告警节流：同一 scope 在间隔内不会再次记录', function (): void {
        TickGuard::reset();

        TickGuard::run('unit', static function (): void {
            throw new RuntimeException('第一次');
        });
        $first = TickGuard::warnedAt('unit');
        ok($first > 0, '第一次失败要留痕');

        TickGuard::run('unit', static function (): void {
            throw new RuntimeException('第二次');
        });
        same($first, TickGuard::warnedAt('unit'), '间隔内重复失败不刷新时间戳（即不再刷日志）');

        // 不同 scope 各自计时：队列挂了不代表调度进程也该闭嘴
        TickGuard::run('other', static function (): void {
            throw new RuntimeException('另一个 scope');
        });
        ok(TickGuard::warnedAt('other') > 0, '不同 scope 独立节流');
    });
};
