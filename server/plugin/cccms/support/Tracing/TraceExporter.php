<?php

declare(strict_types=1);

namespace plugin\cccms\support\Tracing;

use Throwable;

/**
 * span 导出器：JSONL（默认）/ OTLP-HTTP（可选）/ 关闭。
 *
 * ## 为什么默认写文件而不是直连 Collector
 *
 * 链路追踪是"诊断工具"，不是业务链路的一部分。默认直连 Collector 的后果：
 * Collector 没起 / 网络抖动时，每个请求都在等一个超时 —— 排障工具把系统拖慢，
 * 这是最典型的可观测性反模式。默认落 `runtime/logs/trace.jsonl`，由采集端
 * （promtail / filebeat）送走；需要直连时把 `OTEL_TRACES_EXPORTER=otlp` 打开。
 *
 * ## OTLP/HTTP 用 JSON 而不是 protobuf
 *
 * Collector 的 `/v1/traces` 同时接受 `application/json` 与 `application/x-protobuf`。
 * 选 JSON 意味着**不需要** protobuf 扩展、不需要 `google/protobuf` 依赖，
 * 代价是体积大约 2~3 倍 —— 对"每请求几条 span"的量级完全可以接受。
 */
final class TraceExporter
{
    /** 单文件上限：超过就滚成 `.1`（只留一代，进程侧不堆文件） */
    private const MAX_BYTES = 33554432; // 32MB

    /**
     * @param array<int,Span> $spans
     */
    public static function export(array $spans, ?TraceContext $context = null): void
    {
        $driver = strtolower(trim((string)config('plugin.cccms.trace.exporter', 'jsonl')));

        if ($driver === 'none' || $spans === []) {
            return;
        }

        if ($driver === 'otlp' && self::otlp($spans)) {
            return;
        }

        // otlp 失败时回落写文件：宁可多一份本地副本，也不要让这次请求的链路凭空消失
        self::jsonl($spans);
    }

    /**
     * 按 trace id 读回链路（排障入口：拿到用户报的 ID 直接看这一段发生了什么）。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function readTrace(string $traceId, int $limit = 200): array
    {
        if (!TraceContext::isValidTraceId($traceId)) {
            return [];
        }

        $path = self::path();
        if (!is_file($path)) {
            return [];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $rows = [];
        try {
            while (($line = fgets($handle)) !== false && count($rows) < $limit) {
                if (!str_contains($line, $traceId)) {
                    continue;
                }

                $row = json_decode($line, true);
                if (is_array($row) && ($row['trace_id'] ?? '') === $traceId) {
                    $rows[] = $row;
                }
            }
        } finally {
            fclose($handle);
        }

        // 按纳秒起点排序：秒级 timestamp 对同一请求内的 span 全相同，会退化成写入顺序
        usort($rows, static function (array $a, array $b): int {
            $left  = (int)($a['start_unix_ns'] ?? 0);
            $right = (int)($b['start_unix_ns'] ?? 0);

            if ($left !== $right) {
                return $left <=> $right;
            }

            return strcmp((string)($a['timestamp'] ?? ''), (string)($b['timestamp'] ?? ''));
        });

        return $rows;
    }

    /**
     * @param array<int,Span> $spans
     */
    private static function jsonl(array $spans): void
    {
        $path = self::path();
        $dir  = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        self::rotate($path);

        $buffer = '';
        foreach ($spans as $span) {
            $buffer .= (string)json_encode($span->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }

        // LOCK_EX：多 worker 同时追加，不加锁会出现半行 JSON（采集端整行丢弃）
        @file_put_contents($path, $buffer, FILE_APPEND | LOCK_EX);
    }

    /**
     * @param array<int,Span> $spans
     */
    private static function otlp(array $spans): bool
    {
        $endpoint = trim((string)config('plugin.cccms.trace.otlp.endpoint', ''));
        if ($endpoint === '' || !function_exists('curl_init')) {
            return false;
        }

        $url = rtrim($endpoint, '/');
        if (!str_ends_with($url, '/v1/traces')) {
            $url .= '/v1/traces';
        }

        $payload = [
            'resourceSpans' => [[
                'resource' => [
                    'attributes' => [[
                        'key'   => 'service.name',
                        'value' => ['stringValue' => (string)config('plugin.cccms.trace.service_name', 'cccms')],
                    ]],
                ],
                'scopeSpans' => [[
                    'scope' => ['name' => 'cccms/tracing'],
                    'spans' => array_map(static fn (Span $span): array => $span->toOtlp(), $spans),
                ]],
            ]],
        ];

        $headers = ['Content-Type: application/json'];
        foreach ((array)config('plugin.cccms.trace.otlp.headers', []) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $timeout = max(50, (int)config('plugin.cccms.trace.otlp.timeout_ms', 300));

        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            // 毫秒级超时：追踪导出绝不能拖住请求
            CURLOPT_TIMEOUT_MS     => $timeout,
            CURLOPT_CONNECTTIMEOUT_MS => min(200, $timeout),
            CURLOPT_NOSIGNAL       => true,
        ]);

        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        curl_close($ch);

        if ($status >= 200 && $status < 300) {
            return true;
        }

        \support\Log::warning(sprintf('[trace] otlp export failed: status=%d err=%s', $status, $error));

        return false;
    }

    private static function rotate(string $path): void
    {
        $size = @filesize($path);
        if ($size === false || $size < self::MAX_BYTES) {
            return;
        }

        $rotated = $path . '.1';
        if (is_file($rotated)) {
            @unlink($rotated);
        }
        @rename($path, $rotated);
    }

    private static function path(): string
    {
        $configured = trim((string)config('plugin.cccms.trace.jsonl.path', ''));

        return $configured !== '' ? $configured : runtime_path() . '/logs/trace.jsonl';
    }
}
