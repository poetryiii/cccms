<?php

declare(strict_types=1);

namespace plugin\cccms\support\Tracing;

use Throwable;

/**
 * 请求级链路追踪器（OTel 语义的最小子集）。
 *
 * ## 为什么是静态的，以及为什么它不会串请求
 *
 * Webman 是常驻进程，静态属性会跨请求存活 —— 这是本项目明确记录过的坑
 * （`LogChain::$ready` 的 60 秒负缓存、进程内限流表）。
 * 这里仍然用静态，但加了两条硬约束：
 *
 *  1. `begin()` 是**唯一入口**，它先把上一轮的残留清空（`spans` / `stack` 全重置）；
 *  2. `Tracing` 中间件在 `finally` 里调 `flush()`，无论正常返回、抛异常还是客户端断开，
 *     都会把本轮数据导出并清空。
 *
 * Workerman 的 HTTP 进程同一时刻只处理一个请求（非协程模式），因此"当前 span 栈"
 * 是安全的。若将来启用 Swoole 协程，**必须**换成协程上下文（`Workerman\Coroutine\Context`），
 * 否则两个并发协程会写进同一个栈。
 *
 * ## 没有依赖
 *
 * 不引 `open-telemetry/sdk`：它要求 PSR-18 + protobuf + grpc 一整套，而本项目只需要
 * "生成 span、带 traceparent、落 JSONL / 发 OTLP/JSON"。自己写 200 行，换来
 * 不引入 30 个传递依赖，以及 `composer install` 不需要编译扩展。
 */
final class Tracer
{
    /** 当前请求的链路上下文 */
    private static ?TraceContext $context = null;

    /** @var array<int,Span> 已结束、待导出的 span */
    private static array $spans = [];

    /** @var array<int,Span> 进行中的 span（栈顶 = 当前 span） */
    private static array $stack = [];

    /** 本请求是否已经导出（防止重复 flush 写两遍） */
    private static bool $flushed = false;

    /** 被上限丢弃的 span 数（写进日志，避免"链路看起来缺一截"却查不出原因） */
    private static int $dropped = 0;

    /** 开始一轮追踪：清空上一轮的全部状态 */
    public static function begin(TraceContext $context): void
    {
        self::$context = $context;
        self::$spans   = [];
        self::$stack   = [];
        self::$flushed = false;
        self::$dropped = 0;
    }

    public static function context(): ?TraceContext
    {
        return self::$context;
    }

    public static function traceId(): string
    {
        $context = self::$context;

        return $context === null ? '' : $context->traceId;
    }

    /** 当前活跃 span id（没有活跃 span 时回落到链路根 span id） */
    public static function spanId(): string
    {
        $top = self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
        if ($top !== null) {
            return $top->spanId;
        }

        $context = self::$context;

        return $context === null ? '' : $context->spanId;
    }

    public static function sampled(): bool
    {
        $context = self::$context;

        return $context !== null && $context->sampled;
    }

    public static function droppedCount(): int
    {
        return self::$dropped;
    }

    /**
     * 开一个 span。parent 自动取当前栈顶（保证父子关系正确），
     * 因此调用方只需要写"我在干什么"，不用手动传上下文。
     *
     * @param array<string,mixed> $attributes
     */
    public static function startSpan(string $name, string $kind = Span::KIND_INTERNAL, array $attributes = []): Span
    {
        $context = self::$context ?? TraceContext::start();
        if (self::$context === null) {
            // 没有中间件兜底（CLI / 队列作业）时自建一条链路：一次命令行调用也算一条链路
            self::begin($context);
        }

        $parent = self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
        $span   = new Span(
            name: $name,
            kind: $kind,
            traceId: $context->traceId,
            spanId: TraceContext::newSpanId(),
            parentSpanId: $parent?->spanId,
        );

        foreach ($attributes as $key => $value) {
            $span->setAttribute((string)$key, $value);
        }

        self::$stack[] = $span;

        return $span;
    }

    /** 结束 span：出栈 + 入待导出列表（超过上限则丢弃并计数） */
    public static function end(Span $span): void
    {
        if ($span->isEnded()) {
            return;
        }
        $span->end();

        // 从栈里摘掉（正常是栈顶；异常路径下可能不是，用值比较稳妥）
        for ($i = count(self::$stack) - 1; $i >= 0; $i--) {
            if (self::$stack[$i] === $span) {
                array_splice(self::$stack, $i, 1);
                break;
            }
        }

        if (self::$spans !== [] && self::maxSpans() > 0 && count(self::$spans) >= self::maxSpans()) {
            self::$dropped++;

            return;
        }

        self::$spans[] = $span;
    }

    /**
     * 包一段调用：自动 try/finally，异常时记录 exception 事件并标记 error。
     *
     * 用它而不是手工 `startSpan` + `end`，是因为异常路径最容易漏 `end()` ——
     * 漏掉的 span 不会出现在链路上，表现为"这一段凭空消失"。
     *
     * @template T
     * @param callable():T        $fn
     * @param array<string,mixed> $attributes
     * @return T
     */
    public static function span(string $name, callable $fn, string $kind = Span::KIND_INTERNAL, array $attributes = []): mixed
    {
        $span = self::startSpan($name, $kind, $attributes);

        try {
            $result = $fn();
            $span->setStatus(Span::STATUS_OK);

            return $result;
        } catch (Throwable $e) {
            $span->recordException($e);
            throw $e;
        } finally {
            self::end($span);
        }
    }

    /**
     * 导出本轮 span 并清空状态。
     *
     * 导出绝不能影响业务：任何异常都在这里吞掉并写一行 warning ——
     * 链路追踪挂掉不该让一个正常的登录请求变成 500。
     */
    public static function flush(): void
    {
        if (self::$flushed) {
            return;
        }
        self::$flushed = true;

        $spans = self::$spans;
        self::$spans = [];
        self::$stack = [];

        if ($spans === [] || !self::sampled()) {
            self::$context = null;

            return;
        }

        try {
            TraceExporter::export($spans, self::$context);
        } catch (Throwable $e) {
            \support\Log::warning('[trace] export failed: ' . $e->getMessage());
        } finally {
            self::$context = null;
        }
    }

    /** 仅测试用：把内部状态恢复成"没有链路" */
    public static function reset(): void
    {
        self::$context = null;
        self::$spans   = [];
        self::$stack   = [];
        self::$flushed = false;
        self::$dropped = 0;
    }

    private static function maxSpans(): int
    {
        return max(0, (int)config('plugin.cccms.trace.max_spans', 256));
    }
}
