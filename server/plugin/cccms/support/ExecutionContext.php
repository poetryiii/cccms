<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;

/**
 * 执行期上下文（协程感知）。
 *
 * ## 为什么需要
 *
 * 常驻进程里凡是「进程级静态变量」都可能跨请求存活；开启 Swoole / Swow 协程后
 * 更会**跨协程串号**（A 协程设的身份覆盖被 B 协程读到）。此前各模块各用一套：
 * `DataScope` 用 `WeakMap`（请求级，正确），`SlowSqlMonitor` 用静态 bool，
 * `Tracer` 又是另一套静态上下文。
 *
 * 这里提供统一入口：优先写 **Workerman 协程上下文**（协程隔离，请求结束自动销毁），
 * 没有协程运行时时退回进程内数组（语义与原来的静态值一致）。
 *
 * 用法：
 * ```php
 * $previous = ExecutionContext::get('tenant_override');
 * ExecutionContext::set('tenant_override', $tenantId);
 * try { ... } finally {
 *     $previous === null
 *         ? ExecutionContext::remove('tenant_override')
 *         : ExecutionContext::set('tenant_override', $previous);
 * }
 * ```
 *
 * 不直接暴露 `Coroutine\Context` 的原因：webman 2 在无协程扩展的环境下没有这个类，
 * 各版本 API 也不完全一致；这里用 `method_exists` 探测，缺什么就退回，绝不让
 * 「观测/上下文基础设施」把业务请求打挂。
 */
final class ExecutionContext
{
    /** 无协程运行时的进程内兜底 */
    private static array $fallback = [];

    private static function coroutineClass(): ?string
    {
        $class = 'Workerman\\Coroutine\\Context';

        return class_exists($class) && method_exists($class, 'get') && method_exists($class, 'set')
            ? $class
            : null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $class = self::coroutineClass();
        if ($class !== null) {
            try {
                return $class::get($key, $default);
            } catch (Throwable) {
                // 落到进程内兜底
            }
        }

        return self::$fallback[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $class = self::coroutineClass();
        if ($class !== null) {
            try {
                $class::set($key, $value);

                return;
            } catch (Throwable) {
                // 落到进程内兜底
            }
        }

        self::$fallback[$key] = $value;
    }

    public static function remove(string $key): void
    {
        $class = self::coroutineClass();
        if ($class !== null) {
            // 不同 workerman 版本的删除方法名不一致（delete / del / unset），
            // 探测不到时统一写成 null：读取方用 `=== null` 判定「未设置」，
            // 语义等价且不会把「删不掉」变成「串上下文」。
            foreach (['delete', 'del', 'unset'] as $method) {
                if (method_exists($class, $method)) {
                    try {
                        $class::$method($key);

                        return;
                    } catch (Throwable) {
                        break;
                    }
                }
            }

            try {
                $class::set($key, null);
                unset(self::$fallback[$key]);

                return;
            } catch (Throwable) {
                // 落到进程内兜底
            }
        }

        unset(self::$fallback[$key]);
    }

    /** 供测试复位（无协程运行时下清掉进程内兜底） */
    public static function reset(): void
    {
        self::$fallback = [];
    }
}
