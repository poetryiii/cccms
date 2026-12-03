<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\OperationLog;
use plugin\cccms\support\FilterInput;

/**
 * 操作日志：设备 / 风险分析（借鉴 who.1ms.dog 的「匿名计数」但改为自有租户维度）。
 *
 * 把「网站眼里的你」那套检测从「单条日志画像」升级到「跨会话聚合」：
 *   - 设备交换：同一账号出现 >1 个 device_fp → 疑似账号共享 / 代投
 *   - 跨国跳跃：同一账号出现 >1 个国家 → 疑似代理 / 异地登录
 *   - 机房 / 代理：risk_level=2 的操作占比（ISP 命中代理关键词）
 *
 * 与 `LogAnalysisTrait` 同源：走同一份 `newScopedQuery()`，数据范围对聚合同样生效。
 *
 * 由 `LogLogic` 组合。
 */
trait LogDeviceTrait
{
    /** 分析默认回看天数 */
    private const DEVICE_DAYS = 30;

    /** 分析最多回看天数 */
    private const DEVICE_MAX_DAYS = 90;

    /** TOP 榜取前几名 */
    private const DEVICE_TOP = 10;

    /** 样本上限（按最近 id 倒序取，避免把整段历史拉进内存） */
    private const DEVICE_SAMPLE = 5000;

    /**
     * 设备 / 风险分析视图。
     *
     * @param array<string,mixed> $params days / start / end
     * @return array{
     *   range:array{start:string,end:string},
     *   summary:array{total:int,users:int,devices:int,countries:int,proxy:int,high_risk:int},
     *   risk_dist:array<int,array{risk_level:int,count:int}>,
     *   device_swaps:array<int,array{username:string,device_count:int,log_count:int}>,
     *   country_jumps:array<int,array{username:string,country_count:int,log_count:int}>,
     *   proxy_users:array<int,array{username:string,count:int}>
     * }
     */
    public static function deviceAnalysis(array $params = []): array
    {
        [$start, $end] = self::deviceRange($params);

        $base = static fn () => OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end);

        $agg = $base()
            ->field(
                'COUNT(*) AS total,'
                . ' COUNT(DISTINCT user_id) AS users,'
                . " COUNT(DISTINCT CASE WHEN device_fp <> '' THEN device_fp END) AS devices,"
                . " COUNT(DISTINCT CASE WHEN country_ip <> '' THEN country_ip END) AS countries,"
                . ' SUM(risk_level = 2) AS proxy,'
                . ' SUM(risk_level = 2) AS high_risk,'
                . ' SUM(risk_level = 1) AS warn,'
                . ' SUM(risk_level = 0) AS normal'
            )
            ->select()
            ->toArray();

        $a = $agg[0] ?? [];
        $summary = [
            'total'     => (int)($a['total'] ?? 0),
            'users'     => (int)($a['users'] ?? 0),
            'devices'   => (int)($a['devices'] ?? 0),
            'countries' => (int)($a['countries'] ?? 0),
            'proxy'     => (int)($a['proxy'] ?? 0),
            'high_risk' => (int)($a['high_risk'] ?? 0),
            'warn'      => (int)($a['warn'] ?? 0),
            'normal'    => (int)($a['normal'] ?? 0),
        ];

        return [
            'range'        => ['start' => $start, 'end' => $end],
            'summary'      => $summary,
            'risk_dist'    => self::riskDist($start, $end),
            'top_devices'  => self::topDevices($start, $end),
            'country_dist' => self::countryDist($start, $end),
            'recent_risk'  => self::recentRisk($start, $end),
            'device_swaps' => self::deviceSwaps($start, $end),
            'country_jumps' => self::countryJumps($start, $end),
            'proxy_users'  => self::proxyUsers($start, $end),
        ];
    }

    /**
     * 风险等级分布（0 正常 / 1 注意 / 2 高风险）。
     *
     * @return array<int,array{risk_level:int,count:int}>
     */
    private static function riskDist(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->field('risk_level, COUNT(*) AS count')
            ->group('risk_level')
            ->select()
            ->toArray();

        $dist = [0 => 0, 1 => 0, 2 => 0];
        foreach ($rows as $row) {
            $lv = (int)$row['risk_level'];
            if (isset($dist[$lv])) {
                $dist[$lv] = (int)$row['count'];
            }
        }

        return array_map(
            static fn (int $lv, int $count): array => ['risk_level' => $lv, 'count' => $count],
            array_keys($dist),
            $dist
        );
    }

    /**
     * 设备交换：同一账号出现 >1 个 device_fp。
     *
     * @return array<int,array{username:string,device_count:int,log_count:int}>
     */
    private static function deviceSwaps(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->where('device_fp', '<>', '')
            ->field('user_id, ANY_VALUE(username) AS username, COUNT(DISTINCT device_fp) AS device_count, COUNT(*) AS log_count')
            ->group('user_id')
            ->having('device_count > 1')
            ->order('device_count', 'desc')
            ->limit(self::DEVICE_TOP)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'username'     => (string)$row['username'],
                'device_count' => (int)$row['device_count'],
                'log_count'    => (int)$row['log_count'],
            ],
            $rows
        );
    }

    /**
     * 跨国跳跃：同一账号出现 >1 个国家。
     *
     * @return array<int,array{username:string,country_count:int,log_count:int}>
     */
    private static function countryJumps(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->where('country_ip', '<>', '')
            ->field('user_id, ANY_VALUE(username) AS username, COUNT(DISTINCT country_ip) AS country_count, COUNT(*) AS log_count')
            ->group('user_id')
            ->having('country_count > 1')
            ->order('country_count', 'desc')
            ->limit(self::DEVICE_TOP)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'username'      => (string)$row['username'],
                'country_count' => (int)$row['country_count'],
                'log_count'     => (int)$row['log_count'],
            ],
            $rows
        );
    }

    /**
     * 机房 / 代理出口最多的账号（risk_level=2）。
     *
     * @return array<int,array{username:string,count:int}>
     */
    private static function proxyUsers(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->where('risk_level', 2)
            ->field('user_id, ANY_VALUE(username) AS username, COUNT(*) AS count')
            ->group('user_id')
            ->order('count', 'desc')
            ->limit(self::DEVICE_TOP)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'username' => (string)$row['username'],
                'count'    => (int)$row['count'],
            ],
            $rows
        );
    }

    /**
     * 设备指纹清单：出现次数最多的指纹，附账号数 / 操作数 / 代表国家 / 最高风险。
     *
     * @return array<int,array{device_fp:string,user_count:int,log_count:int,country:string,risk_level:int,last_time:string}>
     */
    private static function topDevices(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->where('device_fp', '<>', '')
            ->field(
                'device_fp,'
                . ' COUNT(DISTINCT user_id) AS user_count,'
                . ' COUNT(*) AS log_count,'
                . ' MAX(country_ip) AS country,'
                . ' MAX(risk_level) AS risk_level,'
                . ' MAX(create_time) AS last_time'
            )
            ->group('device_fp')
            ->order('log_count', 'desc')
            ->limit(self::DEVICE_TOP)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'device_fp'  => (string)$row['device_fp'],
                'user_count' => (int)$row['user_count'],
                'log_count'  => (int)$row['log_count'],
                'country'    => (string)$row['country'],
                'risk_level' => (int)$row['risk_level'],
                'last_time'  => (string)$row['last_time'],
            ],
            $rows
        );
    }

    /**
     * 国家分布：操作来自哪些国家，各自的操作数 / 账号数 / 高风险数。
     *
     * @return array<int,array{country:string,count:int,users:int,high:int}>
     */
    private static function countryDist(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->where('country_ip', '<>', '')
            ->field(
                'country_ip AS country,'
                . ' COUNT(*) AS count,'
                . ' COUNT(DISTINCT user_id) AS users,'
                . ' SUM(risk_level = 2) AS high'
            )
            ->group('country_ip')
            ->order('count', 'desc')
            ->limit(self::DEVICE_TOP)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'country' => (string)$row['country'],
                'count'   => (int)$row['count'],
                'users'   => (int)$row['users'],
                'high'    => (int)$row['high'],
            ],
            $rows
        );
    }

    /**
     * 最近的高风险操作明细（risk_level=2），用于直接下钻到具体记录。
     *
     * @return array<int,array{id:int,username:string,ip:string,path:string,country_ip:string,risk_level:int,create_time:string}>
     */
    private static function recentRisk(string $start, string $end): array
    {
        $rows = OperationLog::newScopedQuery()
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->where('risk_level', 2)
            ->field('id, username, ip, path, country_ip, risk_level, create_time')
            ->order('id', 'desc')
            ->limit(20)
            ->select()
            ->toArray();

        return array_map(
            static fn (array $row): array => [
                'id'          => (int)$row['id'],
                'username'    => (string)$row['username'],
                'ip'          => (string)$row['ip'],
                'path'        => (string)$row['path'],
                'country_ip'  => (string)$row['country_ip'],
                'risk_level'  => (int)$row['risk_level'],
                'create_time' => (string)$row['create_time'],
            ],
            $rows
        );
    }

    /** 分析窗口：默认回看 DEVICE_DAYS 天，支持 days / start / end */
    private static function deviceRange(array $params): array
    {
        [$start, $end] = FilterInput::range($params['start'] ?? null, $params['end'] ?? null);

        if ($start === '' && $end === '') {
            $days  = (int)($params['days'] ?? self::DEVICE_DAYS);
            $days  = max(1, min(self::DEVICE_MAX_DAYS, $days));
            $start = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        }
        if ($start === '') {
            $start = date('Y-m-d H:i:s', strtotime((string)$end . ' -' . self::DEVICE_DAYS . ' days'));
        }
        if ($end === '') {
            $end = date('Y-m-d H:i:s');
        }

        return [$start, $end];
    }
}
