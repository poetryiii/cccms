<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use support\Redis;
use Throwable;

/**
 * 降级计数器（进程内，随 `/metrics` 暴露）。
 *
 * 为什么需要：本项目有多条「依赖故障时降级继续」的路径（Redis 不可用时限流放行、
 * 幂等退化为不幂等、黑名单读失败按未撤销处理……）。这些取舍本身是对的，
 * 但如果**降级完全静默**，运维会以为一切正常，直到有人发现「登出没生效」。
 *
 * 契约：
 *   - 每次降级至少计数一次（`Mark`），进程内累加，不落库、不上报网络；
 *   - 日志按组件做 60 秒节流：Redis 抖动时一行日志/分钟，而不是每个请求一行；
 *   - 计数只用于观测，**绝不**影响业务返回值。
 */
final class Degradation
{
    /** 组件 => 次数 */
    private static array $counters = [];

    /** 组件 => 上次写日志的时间戳（节流用） */
    private static array $lastLog = [];

    /** 同一组件的日志最小间隔（秒） */
    private const THROTTLE = 60;

    /** 跨 worker 汇总用的 Redis Hash：组件 => 累计次数（重启归零，按 counter 采集） */
    private const REDIS_KEY = 'cccms:degraded';

    /**
     * 记录一次降级。
     *
     * @param string $component 组件名（`token_blacklist` / `idempotency` / `rate_limit` …）
     * @param string $reason    失败原因（会截断，避免异常栈把日志撑爆）
     */
    public static function mark(string $component, string $reason = ''): void
    {
        self::$counters[$component] = (self::$counters[$component] ?? 0) + 1;

        // 进程内计数只能反映「抓 /metrics 时碰巧命中的那个 worker」。
        // 写一份到 Redis Hash，多实例下也能汇总；Redis 挂了就退回进程内视角。
        try {
            Redis::hIncrBy(self::REDIS_KEY, $component, 1);
        } catch (Throwable) {
            // 降级计数本身不能再抛错
        }

        $now = time();
        if ($now - (self::$lastLog[$component] ?? 0) < self::THROTTLE) {
            return;
        }
        self::$lastLog[$component] = $now;

        try {
            Log::channel('degrade')->warning(sprintf(
                '[degraded] component=%s count=%d reason=%s',
                $component,
                self::$counters[$component],
                mb_substr($reason, 0, 200)
            ));
        } catch (Throwable) {
            // 观测能力本身不能再抛错
        }
    }

    /**
     * 降级次数（优先取跨 worker 汇总值）。
     *
     * @return array<string,int>
     */
    public static function counters(): array
    {
        try {
            $all = Redis::hGetAll(self::REDIS_KEY);
            if (is_array($all) && $all !== []) {
                $result = [];
                foreach ($all as $component => $count) {
                    $result[(string)$component] = (int)$count;
                }

                return $result;
            }
        } catch (Throwable) {
            // Redis 不可用：退回进程内视角
        }

        return self::$counters;
    }

    /** 供测试复位 */
    public static function reset(): void
    {
        self::$counters = [];
        self::$lastLog   = [];
    }
}
