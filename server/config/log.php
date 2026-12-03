<?php

declare(strict_types=1);

/**
 * 日志 channel 定义。
 *
 * ## 两种落地形态，用 `LOG_FORMAT` 切换
 *
 * | LOG_FORMAT | 形态 | 适合 |
 * |---|---|---|
 * | `line`（默认） | 人类可读的 `[时间] channel.LEVEL: 消息 {context}` | 本地开发、单机 tail |
 * | `json` | 一行一个 JSON 对象 | 容器 / 日志聚合（Loki、ELK、CloudWatch） |
 *
 * 为什么默认还是 line：生产上「SSH 上去 tail 一眼」仍是排障主力手段，JSON 在终端里没法读。
 * 但只要日志要送到聚合系统，就必须是 JSON —— 多行堆栈会被采集端切成互不相关的碎行。
 *
 * ## extra 字段（由 RequestContextProcessor 注入）
 *
 * 每条日志都带 `trace_id` / `action_id` / `session_id` / `user_id` / `tenant_id` /
 * `method` / `path`，与 `sys_log` 表同名同义：用户报的那串操作 ID 可以直接在 Loki / Kibana
 * 里 join 到具体日志行，不用靠时间戳猜。字段说明与采集端配置见 `docs/运维部署手册.md`
 * 的「日志采集」一节。
 *
 * ## 轮转与保留
 *
 * 一律按天轮转 7 份（`RotatingFileHandler` 的 maxFiles）。超过 7 天的日志由聚合端
 * （Loki 保留期 / ES ILM）负责，进程侧不堆文件 —— 常驻进程写满磁盘只会在半夜发作。
 *
 * ## 写盘失败不能抛
 *
 * 全部 channel 用 SafeRotatingFileHandler 而不是原生 RotatingFileHandler：
 * 目录不可写（`runtime/logs` 属主被 root 改掉是线上最常见的一种）时，原生处理器会抛
 * UnexpectedValueException，把「已经成功的授权 / 同步」变成 500。日志是旁路，不该改变业务结果。
 */

use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Logger;
use plugin\cccms\support\Log\RequestContextProcessor;
use plugin\cccms\support\Log\SafeRotatingFileHandler;

/** 是否输出 JSON（采集端要求单行；默认人类可读） */
$json = strtolower(trim((string)(getenv('LOG_FORMAT') ?: 'line'))) === 'json';

/** 统一挂到每个 channel：没有它，聚合后的日志无法按请求串起来 */
$processors = [[
    'class'       => RequestContextProcessor::class,
    'constructor' => [],
]];

/**
 * 采集形态的格式化器：单行 JSON + 保留堆栈（堆栈会作为字符串字段，不会被切成多行）。
 *
 * `batchMode` 显式传常量而不是 null：Monolog 3 把该参数收紧成了 `int`，
 * 传 null 会在首次写日志时抛 TypeError —— 而日志组件抛错通常没人看见，
 * 表现是「配好了但文件一直空着」。
 */
$jsonFormatter = [
    'class'       => JsonFormatter::class,
    'constructor' => [JsonFormatter::BATCH_MODE_JSON, true, true],
];

/** 人类可读形态：`allowInlineLineBreaks = true` 让堆栈仍然可读 */
$lineFormatter = [
    'class'       => LineFormatter::class,
    'constructor' => [null, 'Y-m-d H:i:s', true],
];

/**
 * 「按天轮转、只记 WARNING 及以上」的通用 channel。
 *
 * @param string $file 运行日志文件名
 */
$rotatingChannel = static function (string $file) use ($json, $jsonFormatter, $lineFormatter, $processors): array {
    return [
        'handlers' => [
            [
                'class'       => SafeRotatingFileHandler::class,
                'constructor' => [
                    runtime_path() . '/logs/' . $file,
                    7, // maxFiles
                    Logger::WARNING,
                ],
                'formatter' => $json ? $jsonFormatter : $lineFormatter,
            ],
        ],
        'processors' => $processors,
    ];
};

return [
    // 生产只记 WARNING 及以上：DEBUG 级别在常驻服务里体积不可控，且容易把入参写进磁盘。
    // 排查期用 `APP_DEBUG=true` 临时打开，或后台开关 `log.record_read`。
    'default' => [
        'handlers' => [
            [
                'class'       => SafeRotatingFileHandler::class,
                'constructor' => [
                    runtime_path() . '/logs/webman.log',
                    7, // maxFiles
                    (bool)filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOL)
                        ? Logger::DEBUG
                        : Logger::WARNING,
                ],
                'formatter' => $json ? $jsonFormatter : $lineFormatter,
            ],
        ],
        'processors' => $processors,
    ],

    // 慢接口告警：独立文件便于 tail / 采集（阈值见 sys_config 的 log.slow_threshold）
    'slow' => $rotatingChannel('slow.log'),

    // 异常兜底日志：原来三处都用 `@file_put_contents(..., FILE_APPEND)` 直写文件 ——
    // 无轮转（`route-404.log` 被扫描器打满后没人敢删）、多进程并发追加可能交错半行、
    // 写失败被 `@` 吞掉完全无感知。改成 Monolog 后按天轮转 7 份，与 slow 同款句柄。
    //   route  : 未匹配路由的请求（排查前后端接口对不上）
    //   tenant : 缺租户身份却访问隔离表（多租户越权的早期信号）
    //   scope  : 数据权限规则损坏（配置写错导致过滤失效）
    //   client : 前端上报的未捕获异常（浏览器侧白屏 / 渲染报错，带 build_id 与 session_id）
    'route'  => $rotatingChannel('route.log'),
    'tenant' => $rotatingChannel('tenant.log'),
    'scope'  => $rotatingChannel('scope.log'),
    'client' => $rotatingChannel('client.log'),
    // 降级事件（Redis 抖动导致黑名单/限流/幂等退化等），带 60 秒节流，见 support\Degradation
    'degrade' => $rotatingChannel('degrade.log'),

    // 告警落盘副本：webhook 未配置或推送失败时，至少留下可检索的记录
    'alert' => $rotatingChannel('alert.log'),

    /*
     * 采集专用：**总是** JSON，与 LOG_FORMAT 无关。
     *
     * 采集端（promtail / filebeat / fluent-bit）只读这一个文件即可拿到全部结构化字段，
     * 不必去解析 default 的人类可读行。需要「所有渠道都进聚合」时把 LOG_FORMAT 设成 json，
     * 两个文件一起采也不会重复（文件名不同，Loki 里是两个 stream，按 filename 标签区分）。
     */
    'ship' => [
        'handlers' => [
            [
                'class'       => SafeRotatingFileHandler::class,
                'constructor' => [
                    runtime_path() . '/logs/app.jsonl',
                    7, // maxFiles
                    Logger::INFO,
                ],
                'formatter' => $jsonFormatter,
            ],
        ],
        'processors' => $processors,
    ],
];
