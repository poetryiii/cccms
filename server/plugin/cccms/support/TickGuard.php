<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use Throwable;

/**
 * 常驻进程「每拍一次」的保护壳：依赖抖动时**跳过这一拍**，而不是让进程退出。
 *
 * 为什么必须这么做：`Timer::add()` 回调里抛出的异常会冒到 Workerman 的事件循环，
 * 被它当成致命错误 `stopAll(250)`，主进程随即重启子进程 —— 而重启后的第一拍
 * 还是同一个异常。库挂 10 分钟就是上百次重启：
 *
 *   1. 日志被同一条错误刷满，真正的信息（`[2002] 连接被拒`）被埋在堆栈里；
 *   2. 多个 worker 抢着轮转同一个 `workerman.log`，Windows 上直接报
 *      `rename(...): 拒绝访问` —— 把「库连不上」伪装成权限问题；
 *   3. 作业表一行都没动，重启毫无收益。
 *
 * 取舍：只记**节流后的 warning**（同一 scope 最短 30 秒一条）。作业本身的失败仍由
 * `Queue::run()` 记 error 并计入 attempts —— 不能把「依赖不可用」写成「作业失败」，
 * 否则一次库故障会把整个队列的 attempts 耗尽、全部推进死信。
 */
final class TickGuard
{
    /** 同一 scope 的告警最短间隔（秒）：库挂时每秒一条等于没告警 */
    public const WARN_INTERVAL = 30;

    /**
     * 上次告警时间（scope => Unix 秒）。
     *
     * 静态属性在这里是安全的：TickGuard 只在常驻进程的 tick 里用，
     * 生命周期与 worker 相同，不会跨请求串味。
     *
     * @var array<string,int>
     */
    private static array $lastWarn = [];

    /**
     * 跑一拍。
     *
     * @param string   $scope 进程 / 环节名，出现在日志前缀里（如 `job_queue`）
     * @param callable $fn    本拍要做的事
     * @return bool 本拍是否正常完成（false = 已记录并跳过）
     */
    public static function run(string $scope, callable $fn): bool
    {
        try {
            $fn();

            return true;
        } catch (Throwable $e) {
            self::report($scope, $e);

            return false;
        }
    }

    /** 上次给该 scope 记告警的时间；0 = 从未记过。 */
    public static function warnedAt(string $scope): int
    {
        return self::$lastWarn[$scope] ?? 0;
    }

    /** @internal 仅供用例重置节流状态 */
    public static function reset(): void
    {
        self::$lastWarn = [];
    }

    private static function report(string $scope, Throwable $e): void
    {
        $now = time();
        if ($now - (self::$lastWarn[$scope] ?? 0) < self::WARN_INTERVAL) {
            return;
        }

        self::$lastWarn[$scope] = $now;

        Log::warning(sprintf(
            '[%s] 本轮跳过（依赖不可用？）：%s: %s @ %s:%d',
            $scope,
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }
}
