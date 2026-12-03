<?php

declare(strict_types=1);

namespace plugin\cccms\support\Tracing;

/**
 * 一次链路追踪的上下文（W3C Trace Context）。
 *
 * ## 为什么不用自研的 `260918143012-a1b2c3d4e5f6`
 *
 * 旧格式带日期前缀和短横线，人能读，但**任何采集端都不认**：OTel / Jaeger / Tempo
 * 一律按 `version-traceid-spanid-flags` 的 16 进制格式解析。要接标准链路追踪，
 * trace id 必须是 32 位小写 16 进制、span id 必须是 16 位 —— 两者都正好等于
 * `sys_log.trace_id`（varchar 32）的宽度，因此换格式不需要改表。
 *
 * ## traceparent 的三段含义
 *
 * ```
 * 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01
 * │  │                                │                │
 * │  │                                │                └─ flags：bit0=1 采样
 * │  │                                └─ 上游 span id（本次请求的 parent）
 * │  └─ trace id（跨进程不变）
 * └─ version（当前固定 00）
 * ```
 *
 * 全 0 的 trace id / span id 是非法值（规范明确禁止），必须丢弃重新生成：
 * 放过它会让所有客户端都"共享"同一条链路，日志聚合会串成一场灾难。
 */
final class TraceContext
{
    /** 当前协议版本 */
    public const VERSION = '00';

    /** 采样标志位 */
    public const FLAG_SAMPLED = '01';

    public function __construct(
        public readonly string $traceId,
        public readonly string $spanId,
        /** 上游 span id；null = 本服务是链路起点 */
        public readonly ?string $parentSpanId = null,
        public readonly bool $sampled = true,
        /** W3C tracestate：上游的厂商附加状态，原样透传 */
        public readonly string $traceState = '',
    ) {
    }

    /** 生成一条全新链路（本服务为起点） */
    public static function start(bool $sampled = true): self
    {
        return new self(self::newTraceId(), self::newSpanId(), null, $sampled);
    }

    /**
     * 保留上游 trace id / parent，但覆盖采样决定。
     *
     * 采样率是本服务的容量决策，不能由请求头说了算：否则匿名请求只要带一个
     * `traceparent: ...-01` 就能强制全量落盘，形成写放大攻击。
     */
    public function withSampled(bool $sampled): self
    {
        return new self(
            $this->traceId,
            $this->spanId,
            $this->parentSpanId,
            $sampled,
            $this->traceState
        );
    }

    /**
     * 解析上游 `traceparent`。
     *
     * 只做长度/字符集/非全零校验，不认识的版本号直接丢弃（规范要求 v00 之外先降级为
     * "不传播"而不是猜）—— 猜错的代价是链路断在中间，比不接更难受。
     */
    public static function fromTraceparent(string $header): ?self
    {
        $value = trim($header);
        if ($value === '') {
            return null;
        }

        $parts = explode('-', $value);
        if (count($parts) < 4) {
            return null;
        }

        [$version, $traceId, $spanId, $flags] = $parts;

        if ($version !== self::VERSION) {
            return null;
        }
        if (preg_match('/^[0-9a-f]{32}$/', $traceId) !== 1 || $traceId === str_repeat('0', 32)) {
            return null;
        }
        if (preg_match('/^[0-9a-f]{16}$/', $spanId) !== 1 || $spanId === str_repeat('0', 16)) {
            return null;
        }
        if (preg_match('/^[0-9a-f]{2}$/', $flags) !== 1) {
            return null;
        }

        return new self(
            traceId: $traceId,
            // 本地 span 必须是新的：沿用上游 span id 会让"一个 span 出现在两个进程"
            spanId: self::newSpanId(),
            parentSpanId: $spanId,
            sampled: (hexdec($flags) & 1) === 1,
            traceState: (string)($parts[4] ?? ''),
        );
    }

    /** 是否为"外部带进来的链路"（有上游 parent） */
    public function isRemote(): bool
    {
        return $this->parentSpanId !== null;
    }

    /** 回写给调用方 / 传给下游的 `traceparent` */
    public function traceparent(): string
    {
        return implode('-', [
            self::VERSION,
            $this->traceId,
            $this->spanId,
            $this->sampled ? self::FLAG_SAMPLED : '00',
        ]);
    }

    /** 32 位小写 16 进制 trace id */
    public static function newTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** 16 位小写 16 进制 span id */
    public static function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** 判断一个字符串是否是合法的 trace id（外部传入的 `X-Trace-Id` 也要过这一关） */
    public static function isValidTraceId(string $traceId): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $traceId) === 1 && $traceId !== str_repeat('0', 32);
    }
}
