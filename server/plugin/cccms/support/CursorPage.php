<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\db\BaseQuery;

/**
 * 游标分页（keyset pagination，序号 83）。
 *
 * `LIMIT 100000, 15` 在 MySQL 上是「先扫过前 10 万行再丢掉」，翻到第 6000 页时
 * 一次查询就是几百毫秒到几秒，而且越翻越慢。游标分页改成「从上一页最后一条之后取」，
 * 无论翻到多深，代价都只有 `WHERE id < ? ORDER BY id DESC LIMIT 15` 一次索引区间扫描。
 *
 * 取舍（必须在调用处想清楚，不能无脑替换 offset 分页）：
 *   - **拿不到总数**：`total` 需要另算一次 count，大表上本身就是慢查询；
 *   - **只能按「单调且唯一」的列翻**：`id` / `(create_time, id)`；按「状态」这种低基数列
 *     翻页会漏数据（大量相同值无法排序定位）；
 *   - **不能跳页**：前端只能「加载更多 / 上一页」。
 *
 * 因此它只给「越翻越深、不需要总数」的列表用（日志 / 明细流水 / 导出），
 * 常规配置类表格继续用 {@see PageQuery::paginate()}。
 *
 * 游标编码成 base64url 的 JSON：前端只当不透明字符串原样回传。
 * 不加密 —— 游标里只有「上一页最后一行的排序值」，本来就在当前列表里可见。
 */
final class CursorPage
{
    /** 游标里排序值的最大字符数（时间列 / 字符串主键都够用） */
    private const VALUE_MAX = 64;

    /**
     * @param  BaseQuery           $query     已带 where / field 的查询（不要再自己 order）
     * @param  array<string,mixed> $params    读 `cursor` / `limit`
     * @param  string              $field     单调唯一列（默认 id）
     * @param  int                 $defaultLimit
     * @param  string              $direction asc|desc
     * @return array{list:array<int,array<string,mixed>>,next_cursor:?string,has_more:bool}
     */
    public static function paginate(
        BaseQuery $query,
        array $params,
        string $field = 'id',
        int $defaultLimit = PageInput::DEFAULT_LIMIT,
        string $direction = 'desc'
    ): array {
        ['limit' => $limit] = PageInput::of($params, $defaultLimit);
        $dir = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        $cursor = self::decode((string)($params['cursor'] ?? ''), $field);
        if ($cursor !== null) {
            // 从「上一页最后一条」之后开始：严格不等，避免重复返回边界行
            $query->where($field, $dir === 'asc' ? '>' : '<', $cursor);
        }

        // 多取一条判断是否还有下一页：比再算一次 count 便宜得多
        $rows = $query->order($field, $dir)->limit($limit + 1)->select()->toArray();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $next = null;
        if ($hasMore && $rows !== []) {
            $last = $rows[count($rows) - 1];
            $next = self::encode($last[$field] ?? null, $field);
        }

        return ['list' => $rows, 'next_cursor' => $next, 'has_more' => $hasMore];
    }

    /** 编码游标（字段名一起编进去，防止把 A 列表的游标用到 B 列表上） */
    public static function encode(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $json = (string)json_encode(['f' => $field, 'v' => $value], JSON_UNESCAPED_UNICODE);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * 解码游标；非法 / 字段不匹配 / 值过长一律当「没有游标」（从第一页开始）。
     *
     * 不抛异常：游标是前端保存的字符串，用户手改 / 换列表复用都会产生脏值，
     * 报错只会让人以为列表坏了；从头返回是明确且安全的降级。
     */
    public static function decode(string $cursor, string $field): mixed
    {
        $cursor = trim($cursor);
        if ($cursor === '') {
            return null;
        }

        $padded = strtr($cursor, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['f'] ?? '') !== $field) {
            return null;
        }

        $value = $decoded['v'] ?? null;
        if (!is_scalar($value) || mb_strlen((string)$value) > self::VALUE_MAX) {
            return null;
        }

        return $value;
    }
}
