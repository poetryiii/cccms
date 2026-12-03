<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\OperationLog;
use plugin\cccms\support\FilterInput;

/**
 * 操作日志：登录分析（趋势、Top、异地/换 IP 变化）。
 *
 * 聚合按「时间粒度自适应」进行：窗口越长粒度越粗，否则一年的日志
 * 按小时分组会把图表打成一堵墙。粒度规则见 `granularity()`。
 *
 * 由 `LogLogic` 组合。
 */
trait LogAnalysisTrait
{
    /**
     * 登录安全分析：撞库 / 爆破 / 异地登录的聚合视图。
     *
     * 数据源与列表页完全一致（`path = '/auth/login'`，`status` 1 成功 / 0 失败），
     * 且走同一份 `newScopedQuery()` —— **数据范围对聚合同样生效**：
     * 「仅本人」档的管理员只看得到自己的登录记录，不会从聚合视图里越权看到全站账号。
     *
     * @param  array<string,mixed> $params days / start / end
     * @return array{
     *   range:array{start:string,end:string,granularity:string},
     *   summary:array{total:int,success:int,failed:int,fail_rate:float,users:int,ips:int},
     *   trend:array<int,array{bucket:string,success:int,failed:int}>,
     *   top_users:array<int,array{username:string,count:int}>,
     *   top_ips:array<int,array{ip:string,count:int}>,
     *   ip_changes:array<int,array{username:string,from_ip:string,to_ip:string,time:string}>
     * }
     */
    public static function loginAnalysis(array $params = []): array
    {
        [$start, $end] = self::analysisRange($params);

        $base = static fn () => OperationLog::newScopedQuery()
            ->where('path', self::LOGIN_PATH)
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end);

        // 汇总用**一条**聚合语句取全（原先 4 条 count 分开查）：
        // 窗口内数据只扫一遍，且 `COUNT(DISTINCT ...)` 写在 field 里可以避开
        // `distinct()` —— 那个方法只声明在 `think\db\Query`，不在基类 `BaseQuery` 上。
        $agg = $base()
            ->field(
                'COUNT(*) AS total,'
                . ' SUM(status = 0) AS failed,'
                . ' COUNT(DISTINCT CASE WHEN status = 0 THEN username END) AS users,'
                . " COUNT(DISTINCT CASE WHEN status = 0 AND ip <> '' THEN ip END) AS ips"
            )
            ->select()
            ->toArray();

        $total  = (int)($agg[0]['total'] ?? 0);
        $failed = (int)($agg[0]['failed'] ?? 0);
        $users  = (int)($agg[0]['users'] ?? 0);
        $ips    = (int)($agg[0]['ips'] ?? 0);

        return [
            'range' => [
                'start'       => $start,
                'end'         => $end,
                'granularity' => self::granularity($start, $end),
            ],
            'summary' => [
                'total'     => $total,
                'success'   => $total - $failed,
                'failed'    => $failed,
                'fail_rate' => $total > 0 ? round($failed / $total * 100, 2) : 0.0,
                'users'     => $users,
                'ips'       => $ips,
            ],
            'trend'      => self::loginTrend($start, $end),
            'top_users'  => self::loginTop($base(), 'username'),
            'top_ips'    => self::loginTop($base(), 'ip'),
            'ip_changes' => self::ipChanges($start, $end),
        ];
    }

    /**
     * 统计窗口：默认回看 `ANALYSIS_DAYS` 天，可用 `days` 覆盖，也可用 `start` / `end` 精确指定。
     *
     * @param  array<string,mixed> $params
     * @return array{0:string,1:string}
     */
    private static function analysisRange(array $params): array
    {
        [$start, $end] = FilterInput::range($params['start'] ?? null, $params['end'] ?? null);

        if ($start === '' && $end === '') {
            $days  = (int)($params['days'] ?? self::ANALYSIS_DAYS);
            $days  = max(1, min(self::ANALYSIS_MAX_DAYS, $days));
            $start = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        }
        if ($start === '') {
            $start = date('Y-m-d H:i:s', strtotime((string)$end . ' -' . self::ANALYSIS_DAYS . ' days'));
        }
        if ($end === '') {
            $end = date('Y-m-d H:i:s');
        }

        return [$start, $end];
    }

    /** 按小时或按天聚合（窗口 <= 48 小时用小时，否则用天） */
    private static function granularity(string $start, string $end): string
    {
        $hours = (strtotime($end) - strtotime($start)) / 3600;

        return $hours <= self::HOURLY_LIMIT_HOURS ? 'hour' : 'day';
    }

    /**
     * 成功 / 失败趋势。
     *
     * 用 `DATE_FORMAT` 在库里分桶（而不是把整段日志拉进 PHP），并**补齐空桶**：
     * 否则「某天没有任何登录」会在图上表现为直接跳过去，看不出异常。
     *
     * @return array<int,array{bucket:string,success:int,failed:int}>
     */
    private static function loginTrend(string $start, string $end): array
    {
        $granularity = self::granularity($start, $end);
        $format      = $granularity === 'hour' ? '%Y-%m-%d %H:00' : '%Y-%m-%d';

        // 运行期实例是 `think\db\Query`，但 `newScopedQuery()` 声明的返回类型是基类
        // `BaseQuery`（只声明了公共子集）—— `group()` 只存在于具体类上，这里显式收窄，
        // 而不是把共享方法的签名改宽。
        /** @var \think\db\Query $trendQuery */
        $trendQuery = OperationLog::newScopedQuery();

        $rows = $trendQuery
            ->where('path', self::LOGIN_PATH)
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->field("DATE_FORMAT(create_time, '{$format}') AS bucket, status, COUNT(*) AS num")
            ->group('bucket, status')
            ->select()
            ->toArray();

        $buckets = [];
        foreach ($rows as $row) {
            $bucket = (string)$row['bucket'];
            if (!isset($buckets[$bucket])) {
                $buckets[$bucket] = ['bucket' => $bucket, 'success' => 0, 'failed' => 0];
            }
            // status：1 成功 / 0 失败
            if ((int)$row['status'] === 1) {
                $buckets[$bucket]['success'] += (int)$row['num'];
            } else {
                $buckets[$bucket]['failed'] += (int)$row['num'];
            }
        }

        // 补空桶：从窗口起点按粒度一路补到终点
        $out    = [];
        $cursor = strtotime($granularity === 'hour' ? date('Y-m-d H:00', strtotime($start)) : date('Y-m-d', strtotime($start)));
        $last   = strtotime($end);
        $step   = $granularity === 'hour' ? 3600 : 86400;
        $guard  = 0;

        while ($cursor <= $last && $guard < 4000) {
            $key   = date($granularity === 'hour' ? 'Y-m-d H:00' : 'Y-m-d', $cursor);
            $out[] = $buckets[$key] ?? ['bucket' => $key, 'success' => 0, 'failed' => 0];
            $cursor += $step;
            $guard++;
        }

        // 窗口外的桶（数据里存在但不在补齐区间内）也一并带上，避免丢数据
        foreach ($buckets as $key => $row) {
            if (!in_array($key, array_column($out, 'bucket'), true)) {
                $out[] = $row;
            }
        }

        usort($out, static fn (array $a, array $b): int => strcmp($a['bucket'], $b['bucket']));

        return $out;
    }

    /**
     * 失败 TOP N（用户名 / IP 共用）。
     *
     * @param  \think\db\BaseQuery $query 已限定 path 与窗口的查询
     * @return array<int,array<string,mixed>>
     */
    private static function loginTop($query, string $field): array
    {
        // 收窄成具体类：`group()` 只声明在 `think\db\Query` 上（它继承 `BaseQuery`），
        // 而 `newScopedQuery()` 声明的返回类型是基类。运行期实例就是 `Query`。
        /** @var \think\db\Query $grouped */
        $grouped = $query
            ->where('status', 0)
            ->where($field, '<>', '')
            ->field("{$field} AS name, COUNT(*) AS num");

        $rows = $grouped
            ->group($field)
            ->order('num', 'desc')
            ->limit(self::TOP_LIMIT)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                $field === 'ip' ? 'ip' : 'username' => (string)$row['name'],
                'count'                            => (int)$row['num'],
            ],
            $rows
        );
    }

    /**
     * 异地登录：同一账号的两次**成功**登录之间 IP 发生了变化。
     *
     * 按 id 升序取样本后逐账号比较相邻两次的 IP（忽略空 IP）：只看「与上一次是否相同」，
     * 因此一个账号来回切换网络会被记多次 —— 这正是想看到的信号，不做去重合并。
     *
     * @return array<int,array{username:string,from_ip:string,to_ip:string,time:string}>
     */
    private static function ipChanges(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('path', self::LOGIN_PATH)
            ->where('status', 1)
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->field('id, username, ip, create_time')
            ->order('id', 'desc')
            ->limit(self::IP_CHANGE_SAMPLE)
            ->select()
            ->toArray();

        // 取样是「最近的 N 条」，比较必须按时间正序
        usort($rows, static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);

        $lastIp = [];
        $out    = [];
        foreach ($rows as $row) {
            $username = (string)$row['username'];
            $ip       = trim((string)$row['ip']);
            if ($username === '' || $ip === '') {
                continue;
            }

            if (isset($lastIp[$username]) && $lastIp[$username] !== $ip) {
                $out[] = [
                    'username' => $username,
                    'from_ip'  => $lastIp[$username],
                    'to_ip'    => $ip,
                    'time'     => (string)$row['create_time'],
                ];
            }
            $lastIp[$username] = $ip;
        }

        // 最新的变化排前面
        return array_slice(array_reverse($out), 0, self::TOP_LIMIT);
    }
}
