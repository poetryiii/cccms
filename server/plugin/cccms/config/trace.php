<?php

declare(strict_types=1);

/*
 * 链路追踪（W3C Trace Context + OTLP/JSON）。
 *
 * 全部用环境变量配置，不放进后台「系统配置」：链路追踪是**部署形态**的决定
 * （有没有 Collector、采集端在哪），运维在部署时定；放进后台开关会让
 * 「为什么这台机器没有链路」变成要登录后台才能回答的问题。
 */

return [
    // 总开关。关掉后仍会生成 trace_id（日志要能和前端报的 ID 对上），只是不采集 span
    'enabled' => (bool)filter_var(getenv('OTEL_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),

    // resource.service.name：Tempo / Jaeger 里按这个分组
    'service_name' => (string)(getenv('OTEL_SERVICE_NAME') ?: 'cccms'),

    /*
     * 采样率 0~1。默认 1.0（全采）：本系统的 QPS 量级下全采是负担得起的，
     * 而"随机丢掉一半链路"会让偶发问题恰好灭在样本外。
     * 上量后调 `OTEL_TRACES_SAMPLE_RATIO=0.1`，采样决策会写进 traceparent 的 flags，
     * 保证同一条链路的上下游一致（不会出现"下游采样了、上游没采"的半截链路）。
     */
    'sample_ratio' => (float)(getenv('OTEL_TRACES_SAMPLE_RATIO') ?: 1.0),

    // jsonl（默认，落文件给采集端）| otlp（直连 Collector）| none
    'exporter' => strtolower(trim((string)(getenv('OTEL_TRACES_EXPORTER') ?: 'jsonl'))),

    // 是否接受上游传来的 traceparent（网关 / 上游服务已开链路时打开，本服务接在链路中段）
    'accept_remote' => (bool)filter_var(getenv('OTEL_ACCEPT_REMOTE') ?: 'true', FILTER_VALIDATE_BOOL),

    /*
     * 是否把上游 flags 里的「已采样」当作最终决定。
     * 默认 false：继承 trace id 与 parent，但采样仍以本服务 sample_ratio 为准
     * （上游说不采就不采，上游说采也要过本服务的采样率），避免匿名请求通过
     * `traceparent: ...-01` 强制全量落盘。只有可信网关在前面统一做决策时才开 true。
     */
    'accept_remote_sample' => (bool)filter_var(getenv('OTEL_ACCEPT_REMOTE_SAMPLE') ?: 'false', FILTER_VALIDATE_BOOL),

    // 单请求最多保留多少 span：防止某个循环里打点失控把日志写爆
    'max_spans' => (int)(getenv('OTEL_MAX_SPANS') ?: 256),

    'jsonl' => [
        'path' => (string)(getenv('OTEL_TRACES_FILE') ?: runtime_path() . '/logs/trace.jsonl'),
    ],

    'otlp' => [
        // 例如 http://127.0.0.1:4318（自动补 /v1/traces）
        'endpoint' => (string)(getenv('OTEL_EXPORTER_OTLP_ENDPOINT') ?: ''),
        'timeout_ms' => (int)(getenv('OTEL_EXPORTER_OTLP_TIMEOUT') ?: 300),
        'headers' => [],
    ],
];
