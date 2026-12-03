<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\Tracing\Tracer;
use support\Redis;
use think\facade\Db;
use Throwable;

/**
 * Prometheus 指标（`GET /metrics`）。
 *
 * @data-scope-ignore 指标是平台级聚合：抓取端与后台看板取同一份全量，按数据范围过滤会让总量失去意义
 *
 * ## 为什么不使用进程内计数器
 *
 * Webman 是**多进程**常驻模型（`start.php` 起多个 worker），进程内计数器只能看到
 * 「当前 worker 自己处理过多少请求」，被 Prometheus 抓到哪个进程就报哪个进程的数，
 * 多实例部署时更是完全失真。因此这里**统一从可共享的来源派生**：
 *   - 请求量 / 错误量 / 耗时分位 → `sys_log` 的**滚动窗口**（`log.record_read` 打开时
 *     还包含读请求，默认只有写请求 + 登录）；
 *   - 在线会话数 → Redis 的会话索引 ZSet（`OnlineSession::count()`）；
 *   - 依赖连通性 → 与 `/healthz` 同一套探测；
 *   - 定时任务最近状态 → `sys_crontab_log` 的最新一条。
 *
 * 代价是指标精度受「日志保留策略」影响（日志被清理后窗口内数据会变少），
 * 换来的是**跨进程 / 跨实例口径一致**，这对告警来说比精度更重要。
 *
 * ## 可测性
 *
 * `collect()` 负责取数（有 IO），`render()` 是**纯函数**（快照 → 文本），
 * 因此格式化规则（转义、`# TYPE`、分位命名）可以单测，不需要真库真缓存。
 */
final class Metrics
{
    use MetricsHttpTrait;
    use MetricsCrontabTrait;

    /** 滚动窗口：请求量 / 错误量 / 耗时分位都按它统计 */
    public const WINDOW_SECONDS = 300;

    /**
     * path 维度最多导出多少条（按请求量倒序）。
     *
     * path 来自客户端 URL，是**不受控输入**：扫描器 / 探测路径 / 手输错误地址都会
     * 制造新取值。label 基数失控会让 Prometheus 侧内存爆炸，所以必须截断。
     */
    public const PATH_LIMIT = 20;

    /**
     * 采集指标快照。
     *
     * `$withNode = false` 供只要接口指标的调用方使用（看板总览 `MonitorLogic::overview()`）：
     * 服务器资源那一段要额外发两条 `SHOW ... STATUS` 与一次 `Redis::info()`，
     * 界面刷新频率远高于抓取，没必要每次都查。
     *
     * 统计口径是**平台级聚合**：抓取端与后台看板拿到的必须是同一份数，
     * 不随操作者的数据档位变化（监控数字若随人变化，告警就无法解释）。
     *
     * @return array<string,mixed>
     */
    public static function collect(bool $withNode = true): array
    {
        $since = date('Y-m-d H:i:s', time() - self::WINDOW_SECONDS);

        $snapshot = [
            'window'     => self::WINDOW_SECONDS,
            'scrape_at'  => time(),
            'mysql'      => self::componentUp(static fn () => Db::query('SELECT 1') !== null),
            'redis'      => self::componentUp(static function (): bool {
                $key = 'cccms:metrics:' . bin2hex(random_bytes(4));
                Redis::setex($key, 5, '1');
                $value = Redis::get($key);
                Redis::del($key);

                return $value === '1';
            }),
            'requests'   => self::httpStats($since),
            'paths'      => self::pathStats($since),
            'online'     => OnlineSession::count(),
            'crontab'    => self::crontabStats(),
            'crontab_heartbeat_age' => self::heartbeatAge(),
            'logchain'   => self::logchainStats(),
            'disk'       => HealthProbe::diskStats(),
            'memory'     => HealthProbe::memoryStats(),
            // 追踪采样队列满而丢弃的 span 数：只增不减，> 0 且持续增长说明采样上限偏小
            'trace_dropped' => Tracer::droppedCount(),
        ];

        if ($withNode) {
            // F6：服务器资源（CPU 累计计数器 / 负载 / 系统内存 / 进程 / Redis / MySQL）
            $snapshot['node'] = ServerMetrics::snapshot();
            // 队列积压：抓取才需要（两条聚合 SQL），看板刷新时不查
            $snapshot['jobs'] = JobQueue::stats();
        }

        return $snapshot;
    }

    /**
     * 渲染成 Prometheus 文本格式（`text/plain; version=0.0.4`）。
     *
     * @param array<string,mixed> $snapshot `collect()` 的返回值
     */
    public static function render(array $snapshot): string
    {
        $out = [];
        $add = static function (string $name, string $help, string $type, array $lines) use (&$out): void {
            $out[] = '# HELP ' . $name . ' ' . $help;
            $out[] = '# TYPE ' . $name . ' ' . $type;
            foreach ($lines as $line) {
                $out[] = $line;
            }
        };

        $window = (int)($snapshot['window'] ?? self::WINDOW_SECONDS);
        $windowLabel = 'window="' . $window . 's"';

        $add('cccms_up', '组件连通性：1 = 正常，0 = 不可用。', 'gauge', [
            'cccms_up{component="mysql"} ' . ((int)($snapshot['mysql'] ?? 0)),
            'cccms_up{component="redis"} ' . ((int)($snapshot['redis'] ?? 0)),
        ]);

        // 降级事件：Redis 抖动时黑名单 / 限流 / 幂等都会「放行」，光看 up=0
        // 只知道 Redis 挂了，看不出哪些能力已经降级。这条指标是排障的第一入口。
        $degraded = [];
        foreach (Degradation::counters() as $component => $count) {
            $degraded[] = 'cccms_degraded_total{component="'
                . self::escapeLabel((string)$component) . '"} ' . (int)$count;
        }
        $add('cccms_degraded_total', '依赖故障导致的降级次数（按组件；Redis 重启归零）。', 'counter', $degraded);

        $http = (array)($snapshot['requests'] ?? []);
        $add('cccms_http_requests_total', '滚动窗口内的请求数（来源：sys_log）。', 'gauge', [
            'cccms_http_requests_total{' . $windowLabel . '} ' . (int)($http['total'] ?? 0),
        ]);
        $add('cccms_http_errors_total', '滚动窗口内状态码 >= 400 的响应数。', 'gauge', [
            'cccms_http_errors_total{' . $windowLabel . '} ' . (int)($http['errors'] ?? 0),
        ]);

        $duration = [];
        foreach ((array)($http['quantiles'] ?? []) as $quantile => $seconds) {
            $duration[] = sprintf(
                'cccms_http_request_duration_seconds{quantile="%s"} %s',
                (string)$quantile,
                self::number((float)$seconds)
            );
        }
        $add(
            'cccms_http_request_duration_seconds',
            '滚动窗口内请求耗时（秒，来源：sys_log.cost）。',
            'gauge',
            $duration === [] ? [] : $duration
        );

        // path 维度：每行都带 path 标签，条数受 PATH_LIMIT 约束（见 normalizePath 注释）
        $paths = (array)($snapshot['paths'] ?? []);
        $add(
            'cccms_http_path_requests_total',
            '滚动窗口内按路径聚合的请求数（来源：sys_log，Top ' . self::PATH_LIMIT . '）。',
            'gauge',
            (array)($paths['requests'] ?? [])
        );
        $add(
            'cccms_http_path_errors_total',
            '滚动窗口内按路径聚合的状态码 >= 400 响应数。',
            'gauge',
            (array)($paths['errors'] ?? [])
        );
        $add(
            'cccms_http_path_duration_seconds',
            '滚动窗口内按路径聚合的 P95 耗时（秒，来源：sys_log.cost 采样）。',
            'gauge',
            (array)($paths['duration'] ?? [])
        );

        $add('cccms_online_sessions', '当前在线会话数（Redis 会话索引）。', 'gauge', [
            'cccms_online_sessions ' . (int)($snapshot['online'] ?? 0),
        ]);

        // 队列积压：堵没堵只能靠它告警（日志里看不出「作业排了 10 分钟还没跑」）
        if (isset($snapshot['jobs']) && is_array($snapshot['jobs'])) {
            $jobs = $snapshot['jobs'];
            $backlog = [];
            foreach (['pending', 'running', 'retry', 'dead'] as $status) {
                $backlog[] = 'cccms_job_backlog{status="' . $status . '"} ' . (int)($jobs[$status] ?? 0);
            }
            $add('cccms_job_backlog', '按状态统计的作业条数（来源：sys_job）。', 'gauge', $backlog);

            $oldest = $jobs['oldest_pending_age'] ?? null;
            $add(
                'cccms_job_oldest_pending_age_seconds',
                '队头作业已等待的秒数：> 60 说明消费者跟不上或没有消费者。',
                'gauge',
                is_numeric($oldest) ? ['cccms_job_oldest_pending_age_seconds ' . (int)$oldest] : []
            );

            $jobHeartbeat = $jobs['heartbeat_age'] ?? null;
            $add(
                'cccms_job_heartbeat_age_seconds',
                '队列消费者最近一次心跳距今的秒数（无消费者时为空）。',
                'gauge',
                is_numeric($jobHeartbeat) ? ['cccms_job_heartbeat_age_seconds ' . (int)$jobHeartbeat] : []
            );
        }

        // 追踪：缓冲满时 `Tracer` 会静默丢 span（不报错、不影响业务），
        // 不暴露出来就永远发现不了「链路数据缺了一段」。按 worker 统计，看增长不看绝对值。
        $add('cccms_trace_spans_dropped_total', '追踪缓冲满导致的丢 span 数（按 worker 统计，只增）。', 'counter', [
            'cccms_trace_spans_dropped_total ' . (int)($snapshot['trace_dropped'] ?? 0),
        ]);

        $crontab = (array)($snapshot['crontab'] ?? []);
        $add(
            'cccms_crontab_last_run_status',
            '定时任务最近一次执行状态：1 成功 / 0 失败 / 2 跳过 / 3 超时释放。',
            'gauge',
            (array)($crontab['status_lines'] ?? [])
        );
        $add(
            'cccms_crontab_last_run_timestamp_seconds',
            '定时任务最近一次执行时间（Unix 秒）。',
            'gauge',
            (array)($crontab['time_lines'] ?? [])
        );

        $disk  = (array)($snapshot['disk'] ?? []);
        $diskFree = $disk['free'] ?? null;
        $diskTotal = $disk['total'] ?? null;
        $add('cccms_disk_free_bytes', '运行时目录所在分区的剩余空间（字节）。', 'gauge', is_numeric($diskFree) ? [
            'cccms_disk_free_bytes ' . self::number((float)$diskFree),
        ] : []);
        $add('cccms_disk_total_bytes', '运行时目录所在分区的总空间（字节）。', 'gauge', is_numeric($diskTotal) ? [
            'cccms_disk_total_bytes ' . self::number((float)$diskTotal),
        ] : []);

        $memory = (array)($snapshot['memory'] ?? []);
        $add('cccms_memory_usage_bytes', '当前进程占用内存（字节，memory_get_usage(true)）。', 'gauge', [
            'cccms_memory_usage_bytes ' . (int)($memory['used'] ?? 0),
        ]);
        $limit = (int)($memory['limit'] ?? 0);
        $add(
            'cccms_memory_limit_bytes',
            'php.ini memory_limit（字节）；0 表示未限制。',
            'gauge',
            ['cccms_memory_limit_bytes ' . $limit]
        );

        $add(
            'cccms_crontab_heartbeat_age_seconds',
            '调度进程心跳距今秒数；-1 表示取不到（进程未启动或 Redis 不可用）。',
            'gauge',
            ['cccms_crontab_heartbeat_age_seconds ' . (int)($snapshot['crontab_heartbeat_age'] ?? -1)]
        );

        // ---- 服务器资源（F6）----
        // CPU 导出的是**累计计数器**：抓取端用 rate() 求占用率，服务端不必阻塞采样。
        $node = (array)($snapshot['node'] ?? []);
        $cpu  = $node['cpu'] ?? null;
        $cpuLines = [];
        if (is_array($cpu)) {
            foreach ((array)($cpu['modes'] ?? []) as $mode => $seconds) {
                $cpuLines[] = 'cccms_node_cpu_seconds_total{mode="'
                    . self::escapeLabel((string)$mode) . '"} ' . self::number((float)$seconds);
            }
        }
        $add('cccms_node_cpu_seconds_total', 'CPU 各模式累计时间（秒，来源 /proc/stat）。', 'counter', $cpuLines);

        $cores = ServerMetrics::cpuCount();
        $add('cccms_node_cpu_count', '逻辑 CPU 核数（/proc/cpuinfo）。', 'gauge', $cores === null ? [] : [
            'cccms_node_cpu_count ' . $cores,
        ]);

        $load = $node['load'] ?? null;
        $loadLines = [];
        if (is_array($load)) {
            foreach (['1', '5', '15'] as $index => $period) {
                if (isset($load[$index])) {
                    $loadLines[] = 'cccms_node_load{period="' . $period . '"} ' . self::number((float)$load[$index]);
                }
            }
        }
        $add('cccms_node_load', '系统平均负载（1 / 5 / 15 分钟）。', 'gauge', $loadLines);

        $nodeMemory = (array)($node['memory'] ?? []);
        $add('cccms_node_memory_total_bytes', '系统内存总量（字节，/proc/meminfo）。', 'gauge', is_numeric($nodeMemory['total'] ?? null) ? [
            'cccms_node_memory_total_bytes ' . self::number((float)$nodeMemory['total']),
        ] : []);
        $add('cccms_node_memory_available_bytes', '系统可用内存（MemAvailable）。', 'gauge', is_numeric($nodeMemory['available'] ?? null) ? [
            'cccms_node_memory_available_bytes ' . self::number((float)$nodeMemory['available']),
        ] : []);
        $add('cccms_node_memory_used_percent', '系统内存使用率（%）。', 'gauge', is_numeric($nodeMemory['percent'] ?? null) ? [
            'cccms_node_memory_used_percent ' . self::number((float)$nodeMemory['percent']),
        ] : []);

        $processes = $node['processes'] ?? null;
        $add('cccms_node_processes', '系统进程数（/proc 数字目录计数）。', 'gauge', $processes === null ? [] : [
            'cccms_node_processes ' . (int)$processes,
        ]);

        $uptime = $node['uptime'] ?? null;
        $add('cccms_node_uptime_seconds', '系统运行时长（秒）。', 'gauge', $uptime === null ? [] : [
            'cccms_node_uptime_seconds ' . (int)$uptime,
        ]);

        $redisInfo = (array)($node['redis'] ?? []);
        $add('cccms_redis_used_memory_bytes', 'Redis 已用内存（字节）。', 'gauge', isset($redisInfo['used_memory']) ? [
            'cccms_redis_used_memory_bytes ' . (int)$redisInfo['used_memory'],
        ] : []);
        $add('cccms_redis_connected_clients', 'Redis 当前连接数。', 'gauge', isset($redisInfo['connected_clients']) ? [
            'cccms_redis_connected_clients ' . (int)$redisInfo['connected_clients'],
        ] : []);
        $add('cccms_redis_ops_per_second', 'Redis 每秒操作数（instantaneous_ops_per_sec）。', 'gauge', isset($redisInfo['ops_per_second']) ? [
            'cccms_redis_ops_per_second ' . (int)$redisInfo['ops_per_second'],
        ] : []);
        $add('cccms_redis_rejected_connections_total', 'Redis 因 maxclients 拒绝的连接数。', 'counter', isset($redisInfo['rejected_connections']) ? [
            'cccms_redis_rejected_connections_total ' . (int)$redisInfo['rejected_connections'],
        ] : []);

        // 缓存命中率：验证「配置 / 权限 / 字典 / 会话缓存」是否真的生效。
        // INFO 里的 hits/misses 是 Redis 启动以来的累计值，Redis 重启会归零 —— 按 counter 导出，
        // 由抓取端 rate() 处理重置；命中率另给一条 gauge，避免每个看板自己算。
        $hits   = isset($redisInfo['keyspace_hits']) ? (int)$redisInfo['keyspace_hits'] : null;
        $misses = isset($redisInfo['keyspace_misses']) ? (int)$redisInfo['keyspace_misses'] : null;
        $add('cccms_redis_keyspace_hits_total', 'Redis 键命中次数（累计，重启归零）。', 'counter', $hits === null ? [] : [
            'cccms_redis_keyspace_hits_total ' . $hits,
        ]);
        $add('cccms_redis_keyspace_misses_total', 'Redis 键未命中次数（累计，重启归零）。', 'counter', $misses === null ? [] : [
            'cccms_redis_keyspace_misses_total ' . $misses,
        ]);
        $add('cccms_redis_keyspace_hit_ratio', 'Redis 键命中率（hits / (hits + misses)，累计口径）。', 'gauge', $hits === null || $misses === null || ($hits + $misses) <= 0 ? [] : [
            'cccms_redis_keyspace_hit_ratio ' . self::number($hits / ($hits + $misses)),
        ]);

        $mysqlInfo = (array)($node['mysql'] ?? []);
        $add('cccms_mysql_threads_connected', 'MySQL 当前连接数。', 'gauge', isset($mysqlInfo['threads_connected']) ? [
            'cccms_mysql_threads_connected ' . (int)$mysqlInfo['threads_connected'],
        ] : []);
        $add('cccms_mysql_threads_running', 'MySQL 正在执行查询的连接数。', 'gauge', isset($mysqlInfo['threads_running']) ? [
            'cccms_mysql_threads_running ' . (int)$mysqlInfo['threads_running'],
        ] : []);
        $add('cccms_mysql_connection_usage_percent', 'MySQL 连接数占 max_connections 的比例（%）。', 'gauge', isset($mysqlInfo['connection_usage']) ? [
            'cccms_mysql_connection_usage_percent ' . self::number((float)$mysqlInfo['connection_usage']),
        ] : []);
        $add('cccms_mysql_uptime_seconds', 'MySQL 运行时长（秒）。', 'gauge', isset($mysqlInfo['uptime_seconds']) ? [
            'cccms_mysql_uptime_seconds ' . (int)$mysqlInfo['uptime_seconds'],
        ] : []);
        $add('cccms_mysql_questions_total', 'MySQL 已处理的语句总数。', 'counter', isset($mysqlInfo['questions']) ? [
            'cccms_mysql_questions_total ' . (int)$mysqlInfo['questions'],
        ] : []);
        $add('cccms_mysql_slow_queries_total', 'MySQL 慢查询累计数。', 'counter', isset($mysqlInfo['slow_queries']) ? [
            'cccms_mysql_slow_queries_total ' . (int)$mysqlInfo['slow_queries'],
        ] : []);

        $logchain = (array)($snapshot['logchain'] ?? []);
        $add(
            'cccms_logchain_degraded_total',
            '写入时未能进链的日志条数（签名密钥缺失 / 链表不可用）；-1 表示取值失败。',
            'gauge',
            ['cccms_logchain_degraded_total ' . (int)($logchain['degraded'] ?? -1)]
        );

        $add('cccms_metrics_scrape_timestamp_seconds', '本次抓取时间（Unix 秒）。', 'gauge', [
            'cccms_metrics_scrape_timestamp_seconds ' . (int)($snapshot['scrape_at'] ?? time()),
        ]);

        return implode("\n", $out) . "\n";
    }

}
