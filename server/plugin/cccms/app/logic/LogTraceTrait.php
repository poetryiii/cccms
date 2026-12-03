<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\OperationLog;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;

/**
 * 操作日志：链路检索（trace_id / action_id / session_id 三段定位）。
 *
 * 三段 ID 是排障入口：一次请求、一个业务动作、一次会话各有一套聚合口径，
 * 查询里任何一处漏掉时间窗都会把历史数据全扫一遍。
 *
 * 由 `LogLogic` 组合。
 */
trait LogTraceTrait
{
    /**
     * 按 `trace_id` 聚合**一次请求**的日志（请求级，报错定位用）。
     *
     * 正常只有一条（一个请求写一条日志）；保留它是为了「响应头 / 失败响应体里的
     * trace_id 能直接查到那条记录」，而不是当作操作链路用。
     *
     * 走同一份 `newScopedQuery()`：看不见的日志自然不出现（越权行不泄露）。
     * 未传 / 空 `trace_id` 抛 422，避免「不带条件」把整表捞出来。
     *
     * @return array<string, mixed>
     */
    public static function trace(string $traceId): array
    {
        $traceId = trim($traceId);
        if ($traceId === '') {
            throw new ApiException(I18n::t('log.trace_id_required'), ErrorCode::PARAM_INVALID);
        }

        $list = OperationLog::newScopedQuery()
            ->where('trace_id', $traceId)
            ->order('id', 'asc')
            ->limit(self::TRACE_LIMIT)
            ->select()->toArray();

        $failed = 0;
        $cost   = 0;
        foreach ($list as $row) {
            if ((int)($row['status'] ?? 1) !== 1) {
                $failed++;
            }
            $cost += (int)($row['cost'] ?? 0);
        }

        return [
            'trace_id'  => $traceId,
            'total'     => count($list),
            'failed'    => $failed,
            'cost'      => $cost,
            'truncated' => count($list) >= self::TRACE_LIMIT,
            'list'      => $list,
        ];
    }

    /**
     * 按 `action_id` 聚合**一次用户操作**的全部日志（链路视图的主视图）。
     *
     * 一次操作 = 前端标记的一个边界（进页面 / 一次提交），其间的多个请求共用
     * `action_id`。按 `id` 升序返回，即操作内的时间顺序；`session_id` 取自记录，
     * 前端可据此继续跳到「会话轨迹」。数据范围与列表、trace 完全一致。
     *
     * @return array<string, mixed>
     */
    public static function action(string $actionId): array
    {
        $actionId = trim($actionId);
        if ($actionId === '') {
            throw new ApiException(I18n::t('log.action_id_required'), ErrorCode::PARAM_INVALID);
        }

        $list = OperationLog::newScopedQuery()
            ->where('action_id', $actionId)
            ->order('id', 'asc')
            ->limit(self::ACTION_LIMIT)
            ->select()->toArray();

        $failed    = 0;
        $cost      = 0;
        $sessionId = '';
        foreach ($list as $row) {
            if ((int)($row['status'] ?? 1) !== 1) {
                $failed++;
            }
            $cost += (int)($row['cost'] ?? 0);
            if ($sessionId === '') {
                $sessionId = (string)($row['session_id'] ?? '');
            }
        }

        return [
            'action_id'  => $actionId,
            'session_id' => $sessionId,
            'total'      => count($list),
            'failed'     => $failed,
            'cost'       => $cost,
            'truncated'  => count($list) >= self::ACTION_LIMIT,
            'list'       => $list,
        ];
    }

    /**
     * 会话轨迹：按 `session_id` 读取一段日志（审计视角）。
     *
     * 用 `after_id` 游标而不是页码：日志会持续写入，页码分页在「加载下一页」时
     * 会重复/跳过（偏移量漂移）；游标只依赖不可变的 `id`，追加式加载不会错位。
     *
     * `total` 是**整个会话**的记录数（受数据范围约束），用于前端显示「已加载 / 总数」。
     *
     * @return array<string, mixed>
     */
    public static function session(string $sessionId, int $afterId = 0, int $limit = self::SESSION_PAGE): array
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            throw new ApiException(I18n::t('log.session_id_required'), ErrorCode::PARAM_INVALID);
        }

        $limit = max(1, min(self::SESSION_PAGE_MAX, $limit));
        $base  = static fn () => OperationLog::newScopedQuery()->where('session_id', $sessionId);

        $total = (int)$base()->count();
        $rows  = $base()
            ->where('id', '>', max(0, $afterId))
            ->order('id', 'asc')
            ->limit($limit + 1)
            ->select()->toArray();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $last = $rows === [] ? $afterId : (int)end($rows)['id'];

        return [
            'session_id'  => $sessionId,
            'total'       => $total,
            'next_cursor' => $last,
            'has_more'    => $hasMore,
            'list'        => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return \think\db\BaseQuery
     */
    private static function filtered(array $params)
    {
        $query = OperationLog::newScopedQuery();

        if (!empty($params['username'])) {
            $query->where('username', 'like', '%' . $params['username'] . '%');
        }
        // 请求方法：列头多选，值形如 `GET,POST`
        $methods = FilterInput::values($params['method'] ?? null);
        if ($methods !== []) {
            $query->whereIn('method', $methods);
        }
        if (!empty($params['path'])) {
            $query->where('path', 'like', '%' . $params['path'] . '%');
        }
        if (!empty($params['ip'])) {
            $query->where('ip', 'like', '%' . trim((string)$params['ip']) . '%');
        }
        // 语义化筛选：按权限节点或操作名找（比记 path 直观）
        if (!empty($params['node'])) {
            $query->where('node', 'like', '%' . $params['node'] . '%');
        }
        if (!empty($params['title'])) {
            $query->where('title', 'like', '%' . $params['title'] . '%');
        }
        // 结果：1 成功 / 0 失败（列头多选，值形如 `1,0`）
        $statuses = FilterInput::ints($params['status'] ?? null);
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }
        // 请求 ID：拿到一次请求的报错 trace 后可直接检索
        if (!empty($params['trace_id'])) {
            $query->where('trace_id', trim((string)$params['trace_id']));
        }
        // 操作 ID：一次用户操作（多个请求）的链路
        if (!empty($params['action_id'])) {
            $query->where('action_id', trim((string)$params['action_id']));
        }
        // 会话 ID：一次页面会话的全部轨迹
        if (!empty($params['session_id'])) {
            $query->where('session_id', trim((string)$params['session_id']));
        }
        // 设备画像维度（借鉴 who.1ms.dog 的「服务器看到的」）：按指纹 / 国家 / 风险等级筛选
        if (!empty($params['device_fp'])) {
            $query->where('device_fp', 'like', '%' . trim((string)$params['device_fp']) . '%');
        }
        if (!empty($params['country_ip'])) {
            $query->where('country_ip', 'like', '%' . trim((string)$params['country_ip']) . '%');
        }
        $risks = FilterInput::ints($params['risk'] ?? null);
        if ($risks !== []) {
            $query->whereIn('risk_level', $risks);
        }
        // 操作时间范围（列头时间筛选，值已归一化为 Y-m-d H:i:s）
        [$start, $end] = FilterInput::range($params['start'] ?? null, $params['end'] ?? null);

        // 请求参数 / 返回结果：模糊匹配（text 列只能全表扫，因此单独收敛时间窗）
        $paramsKeywords = self::keywords($params['params_like'] ?? '');
        $resultKeywords = self::keywords($params['result_like'] ?? '');
        if ($paramsKeywords !== [] || $resultKeywords !== []) {
            // 用户给了时间范围就按用户的；没给则默认只看最近 KEYWORD_DAYS 天，
            // 否则 LIKE '%kw%' 会扫全表（日志表通常几十万行起步）
            if ($start === '' && $end === '') {
                $start = date('Y-m-d H:i:s', strtotime('-' . self::KEYWORD_DAYS . ' days'));
            }
            foreach ($paramsKeywords as $keyword) {
                $query->where('params', 'like', '%' . $keyword . '%');
            }
            foreach ($resultKeywords as $keyword) {
                $query->where('result', 'like', '%' . $keyword . '%');
            }
        }

        if ($start !== '') {
            $query->where('create_time', '>=', $start);
        }
        if ($end !== '') {
            $query->where('create_time', '<=', $end);
        }

        return $query;
    }

    /**
     * 多行关键字 → 每行一个 LIKE 条件（多行之间是 AND）。
     *
     * 输入框是多行的（方便粘贴 JSON 片段）：逐行匹配比把整段塞进一个 `%...%`
     * 更实用 —— 换行和缩进不会导致一个字都匹配不上。每行单独转义、限长，最多 20 行。
     *
     * think-orm 的 like 走参数绑定，不存在注入；但不转义的话用户搜 `100%`
     * 会被当成通配符，把整表都命中。
     *
     * @return string[]
     */
    private static function keywords(mixed $raw): array
    {
        $lines = preg_split('/\R/u', (string)$raw) ?: [];
        $list  = [];

        foreach ($lines as $line) {
            $line = mb_substr(trim($line), 0, self::KEYWORD_MAX);
            if ($line !== '') {
                $list[] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $line);
            }
            if (count($list) >= self::KEYWORD_MAX_LINES) {
                break;
            }
        }

        return $list;
    }
}
