<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;
use support\Redis;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 指标采集：HTTP 请求量 / 耗时分位、路径归一化、组件存活与日志链状态。
 *
 * 路径必须先归一化再聚合：`/user/1` 与 `/user/2` 不归一，
 * 指标序列会被高基数打爆。
 *
 * 由 `Metrics` 组合。
 *
 * 本 trait 直查 `sys_log`：聚合口径与 `/metrics` 一致，不看操作者的数据档位
 * （监控不该随「谁能看哪些行」变化）。
 *
 * @data-scope-ignore /metrics 为平台级聚合（IP 白名单、无用户身份）
 */
trait MetricsHttpTrait
{
    /** 分位采样上限：只取窗口内**最近的** N 条再排序，避免大表把内存拉爆 */
    private const SAMPLE_LIMIT = 20000;

    /**
     * 组件连通性探测。
     *
     * 探针抛错即视为不可用；**探测自身的问题不该让整个 `/metrics` 失败**，
     * 所以这里吞掉异常并返回 0（Prometheus 侧会看到 `cccms_up 0` 并触发告警）。
     *
     * @param callable():bool $probe
     */
    private static function componentUp(callable $probe): int
    {
        try {
            return $probe() ? 1 : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * 审计链降级次数。
     *
     * 「密钥缺失 / 链表不可用 → 降级普通插入」是有意取舍，但降级必须可见。
     * 取不到时返回 **-1** 而不是 0：0 会被读成「一切正常」，-1 至少能让看板显示异常。
     *
     * @return array{degraded:int}
     */
    private static function logchainStats(): array
    {
        try {
            $value = Redis::get(LogChain::DEGRADED_KEY);
        } catch (Throwable) {
            return ['degraded' => -1];
        }

        return ['degraded' => ($value === null || $value === false) ? 0 : (int)$value];
    }

    /**
     * 调度进程心跳年龄（秒）。
     *
     * 与 `cccms_crontab_last_run_timestamp_seconds` 的分工：
     * 后者取自「最近一次任务执行」，任务全是每小时一次时天然很旧，
     * 无法区分「进程死了」与「还没到点」；心跳年龄才是进程存活证据。
     * 取不到返回 **-1**（未知），不能当 0（= 刚刚还活着）。
     */
    private static function heartbeatAge(): int
    {
        try {
            $value = Redis::get(CrontabRunner::HEARTBEAT_KEY);
        } catch (Throwable) {
            return -1;
        }

        if ($value === null || $value === false || $value === '') {
            return -1;
        }

        return max(0, time() - (int)$value);
    }

    /**
     * `sys_log` 的直查入口（本 trait 唯一的直查点）。
     *
     * 把「窗口」收在一处：散落的 `Db::name('log')` 迟早会漏掉窗口条件，
     * 而 R5 只能扫到它看得懂的那几种写法。
     *
     * 不带任何数据范围条件：指标是**平台级聚合**，调用方（`/metrics` 抓取端、
     * 后台看板）拿到的必须是同一份数，否则告警阈值与页面显示会各算一套。
     */
    private static function logQuery(string $since): BaseQuery
    {
        return Db::name('log')->where('create_time', '>=', $since);
    }

    /**
     * 窗口内的请求量 / 错误量与耗时分位。
     *
     * 分位取「窗口内最近 `SAMPLE_LIMIT` 条」再在 PHP 里排序：按 `cost` 排序取前 N 条
     * 会得到「最便宜的那批」而不是随机样本，分位数会系统性偏低。
     *
     * @return array{total:int,errors:int,quantiles:array<string,float>}
     */
    private static function httpStats(string $since): array
    {
        try {
            $total  = (int)self::logQuery($since)->count();
            $errors = (int)self::logQuery($since)->where('status_code', '>=', 400)->count();

            $costs = self::logQuery($since)
                ->order('id', 'desc')
                ->limit(self::SAMPLE_LIMIT)
                ->column('cost');
        } catch (Throwable) {
            return ['total' => 0, 'errors' => 0, 'quantiles' => []];
        }

        $costs = array_map('intval', (array)$costs);
        sort($costs);

        $quantiles = [];
        foreach ([0.5, 0.95, 0.99] as $q) {
            $quantiles[(string)$q] = Metrics::quantile($costs, $q) / 1000;   // ms → 秒
        }

        return ['total' => $total, 'errors' => $errors, 'quantiles' => $quantiles];
    }

    /**
     * 窗口内按接口路径聚合：请求数 / 错误数 / 平均耗时 / P95。
     *
     * 两次查询各司其职，**都不做 N+1**：
     *   ① 精确计数走 `GROUP BY path`（`idx_create_time` 覆盖窗口条件）；
     *   ② P95 需要窗口内每条的 cost，复用「最近 SAMPLE_LIMIT 条」再在 PHP 里分组排序，
     *      而不是对每个 path 分别查一次。
     *
     * 返回结构同时服务于 `/metrics`（`lines`）与后台看板（`rows`）。
     *
     * @return array{lines: array{requests: list<string>, errors: list<string>, duration: list<string>}, rows: list<array<string, mixed>>}
     */
    public static function pathStats(string $since): array
    {
        $empty = ['lines' => ['requests' => [], 'errors' => [], 'duration' => []], 'rows' => []];

        try {
            $aggregated = self::logQuery($since)
                ->field('path, COUNT(*) AS total, SUM(status_code >= 400) AS errors, AVG(cost) AS avg_cost')
                ->group('path')
                ->select()
                ->toArray();
        } catch (Throwable) {
            return $empty;
        }

        // 原始 path 先归一化再归并：/user/123 与 /user/456 必须是同一个 label
        $buckets = [];
        foreach ($aggregated as $row) {
            $path = self::normalizePath((string)($row['path'] ?? ''));
            $bucket = $buckets[$path] ?? ['path' => $path, 'total' => 0, 'errors' => 0, 'cost_sum' => 0.0];
            $bucket['total'] += (int)($row['total'] ?? 0);
            $bucket['errors'] += (int)($row['errors'] ?? 0);
            $bucket['cost_sum'] += (float)($row['avg_cost'] ?? 0) * (int)($row['total'] ?? 0);
            $buckets[$path] = $bucket;
        }

        uasort($buckets, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        $buckets = array_slice($buckets, 0, Metrics::PATH_LIMIT, true);

        $samples = self::pathCostSamples($since);

        $lines = ['requests' => [], 'errors' => [], 'duration' => []];
        $rows = [];
        foreach ($buckets as $path => $bucket) {
            $labels = '{path="' . Metrics::escapeLabel($path) . '",window="' . Metrics::WINDOW_SECONDS . 's"}';
            $lines['requests'][] = 'cccms_http_path_requests_total' . $labels . ' ' . $bucket['total'];
            $lines['errors'][] = 'cccms_http_path_errors_total' . $labels . ' ' . $bucket['errors'];
            $lines['duration'][] = 'cccms_http_path_duration_seconds{path="'
                . Metrics::escapeLabel($path) . '",quantile="0.95"} '
                . Metrics::number(Metrics::quantile($samples[$path] ?? [], 0.95) / 1000);

            $rows[] = [
                'path' => $path,
                'total' => $bucket['total'],
                'errors' => $bucket['errors'],
                'avg_cost' => $bucket['total'] > 0 ? round($bucket['cost_sum'] / $bucket['total'], 2) : 0.0,
                'p95' => round(Metrics::quantile($samples[$path] ?? [], 0.95), 2),
            ];
        }

        return ['lines' => $lines, 'rows' => $rows];
    }

    /**
     * 采样窗口内最近的 N 条 `(path, cost)`，按归一化 path 分组并升序。
     *
     * @return array<string,int[]>
     */
    private static function pathCostSamples(string $since): array
    {
        try {
            $rows = self::logQuery($since)
                ->field('path, cost')
                ->order('id', 'desc')
                ->limit(self::SAMPLE_LIMIT)
                ->select()
                ->toArray();
        } catch (Throwable) {
            return [];
        }

        $samples = [];
        foreach ($rows as $row) {
            $samples[self::normalizePath((string)($row['path'] ?? ''))][] = (int)($row['cost'] ?? 0);
        }
        foreach ($samples as &$costs) {
            sort($costs);
        }

        return $samples;
    }

    /**
     * 路径归一化：把「具体值」压成占位符，避免 label 基数失控。
     *
     * 本项目路由没有 `{param}`（一律 query / body 传参），所以出现数字段基本只有两类：
     * ① 扫描器 / 手输的 404 路径；② 未来若加了 RESTful 路径。两者都该合并。
     */
    public static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '(unknown)';
        }
        // 每个模式都用 `(?=/|$)` 锚定**整段**：否则 `/9f8e7d...` 会被 `/9` 先命中，
        // 结果是 `/{n}f8e7d...`，label 反而更碎。
        $path = preg_replace('#/\d+(?=/|$)#', '/{n}', $path) ?? $path;
        $path = preg_replace(
            '#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?=/|$)#i',
            '/{uuid}',
            $path
        ) ?? $path;
        $path = preg_replace('#/[0-9a-f]{16,}(?=/|$)#i', '/{id}', $path) ?? $path;

        return mb_strlen($path) > 80 ? mb_substr($path, 0, 80) . '…' : $path;
    }
}
