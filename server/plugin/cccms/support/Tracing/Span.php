<?php

declare(strict_types=1);

namespace plugin\cccms\support\Tracing;

/**
 * 一个 span（链路中的一段耗时）。
 *
 * 只保留 OTLP 能用得上的最小字段集：名称 / 类型 / 起止 / 状态 / 属性 / 异常。
 * 不建 `Event`、`Link` 这些高级结构 —— 本项目目前的场景是「一次请求 + 若干外部调用」，
 * 把 span 做小，采集侧（JSONL → Loki / OTLP → Tempo）就不用为没人用的字段付成本。
 *
 * `startNs` 用 `hrtime(true)`（单调时钟）：系统时间被 NTP 回拨时，
 * 用 `microtime()` 算出来的耗时会变成负数，链路图会画成反向。
 */
final class Span
{
    public const KIND_SERVER = 'server';
    public const KIND_CLIENT = 'client';
    public const KIND_INTERNAL = 'internal';
    public const KIND_PRODUCER = 'producer';
    public const KIND_CONSUMER = 'consumer';

    public const STATUS_UNSET = 'unset';
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    /** 墙钟起点（秒，带微秒），导出时换算成 unixNano */
    public readonly float $startedAt;

    public readonly int $startNs;

    public ?int $endNs = null;

    public string $status = self::STATUS_UNSET;

    public string $statusMessage = '';

    /** @var array<string,string|int|float|bool> */
    public array $attributes = [];

    /** @var array<int,array{type:string,message:string}> */
    public array $exceptions = [];

    public function __construct(
        public readonly string $name,
        public readonly string $kind,
        public readonly string $traceId,
        public readonly string $spanId,
        public readonly ?string $parentSpanId = null,
    ) {
        $this->startedAt = microtime(true);
        $this->startNs   = hrtime(true);
    }

    /** 属性统一转成标量：对象/数组塞进标记系统会变成 `[object Object]`，反而丢失信息 */
    public function setAttribute(string $key, mixed $value): self
    {
        if (is_bool($value) || is_int($value) || is_float($value)) {
            $this->attributes[$key] = $value;
        } elseif (is_string($value)) {
            // 单值上限 1KB：URL / SQL 这类字段偶尔会很长，不截断会把行撑爆
            $this->attributes[$key] = mb_substr($value, 0, 1024);
        } elseif ($value !== null) {
            $this->attributes[$key] = mb_substr((string)json_encode($value, JSON_UNESCAPED_UNICODE), 0, 1024);
        }

        return $this;
    }

    public function setStatus(string $status, string $message = ''): self
    {
        // 一旦判错就保持：先判 error 后续又 setStatus(ok) 会掩盖真实失败
        if ($this->status === self::STATUS_ERROR) {
            return $this;
        }

        $this->status = $status;
        if ($message !== '') {
            $this->statusMessage = mb_substr($message, 0, 512);
        }

        return $this;
    }

    public function recordException(\Throwable $e): self
    {
        $this->exceptions[] = [
            'type'    => $e::class,
            'message' => mb_substr($e->getMessage(), 0, 512),
        ];
        $this->setAttribute('error.type', $e::class);

        return $this->setStatus(self::STATUS_ERROR, $e->getMessage());
    }

    public function end(): void
    {
        $this->endNs ??= hrtime(true);
    }

    public function durationMs(): float
    {
        $end = $this->endNs ?? hrtime(true);

        return round(($end - $this->startNs) / 1e6, 3);
    }

    public function isEnded(): bool
    {
        return $this->endNs !== null;
    }

    /**
     * 导出用的扁平结构（JSONL 一行）。
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'timestamp'      => date('c', (int)$this->startedAt),
            // 纳秒级起点：`timestamp` 只有秒精度，同一请求内的 span 用它排序会退化成
            // "文件写入顺序"，父子先后看不出来（读回链路时最容易误判）
            'start_unix_ns'  => (string)((int)round($this->startedAt * 1e9)),
            'trace_id'       => $this->traceId,
            'span_id'        => $this->spanId,
            'parent_span_id' => $this->parentSpanId,
            'name'           => $this->name,
            'kind'           => $this->kind,
            'duration_ms'    => $this->durationMs(),
            'status'         => $this->status,
            'status_message' => $this->statusMessage,
            'attributes'     => $this->attributes,
            'exceptions'     => $this->exceptions,
        ];
    }

    /**
     * OTLP/JSON 的单 span 形态（Collector 直接吃 JSON，不需要 protobuf）。
     *
     * @return array<string,mixed>
     */
    public function toOtlp(): array
    {
        $span = [
            'traceId'           => $this->traceId,
            'spanId'            => $this->spanId,
            'name'              => $this->name,
            'kind'              => match ($this->kind) {
                self::KIND_SERVER   => 2,
                self::KIND_CLIENT   => 3,
                self::KIND_PRODUCER => 4,
                self::KIND_CONSUMER => 5,
                default             => 1,
            },
            'startTimeUnixNano' => (string)((int)round($this->startedAt * 1e9)),
            'endTimeUnixNano'   => (string)((int)round(($this->startedAt + $this->durationMs() / 1000) * 1e9)),
            'attributes'        => self::otlpAttributes($this->attributes),
            'status'            => ['code' => $this->status === self::STATUS_ERROR ? 2 : ($this->status === self::STATUS_OK ? 1 : 0)],
        ];

        if ($this->parentSpanId !== null) {
            $span['parentSpanId'] = $this->parentSpanId;
        }
        if ($this->statusMessage !== '') {
            $span['status']['message'] = $this->statusMessage;
        }
        if ($this->exceptions !== []) {
            $span['events'] = array_map(static fn (array $e): array => [
                'name'       => 'exception',
                'timeUnixNano' => (string)((int)round((microtime(true)) * 1e9)),
                'attributes' => self::otlpAttributes(['exception.type' => $e['type'], 'exception.message' => $e['message']]),
            ], $this->exceptions);
        }

        return $span;
    }

    /**
     * @param  array<string,string|int|float|bool> $attributes
     * @return array<int,array{key:string,value:array<string,mixed>}>
     */
    private static function otlpAttributes(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $key => $value) {
            $typed = match (true) {
                is_bool($value)  => ['boolValue' => $value],
                is_int($value)   => ['intValue' => (string)$value],
                is_float($value) => ['doubleValue' => $value],
                default          => ['stringValue' => (string)$value],
            };

            $out[] = ['key' => $key, 'value' => $typed];
        }

        return $out;
    }
}
