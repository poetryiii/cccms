<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Redis;
use Throwable;

/**
 * 在线会话：列表 / 分页 / 统计 / 清理。
 *
 * 会话本体存在 Redis 里（每会话一个 hash + 一个按到期分数排序的 zset），
 * 「按用户扫描」与「按分数裁剪」是两条完全不同的读法：前者用于列表筛选，
 * 后者用于过期回收 —— 混在一起时改一处很容易把另一处一起带走。
 *
 * 由 `OnlineSession` 组合（同一个类，私有方法互调与 `self::` 解析不变）。
 */
trait OnlineSessionQueryTrait
{
    /**
     * 分页查询在线会话（按最后活跃时间倒序）。
     *
     * 列头筛选按字段独立生效（username / ip 包含匹配，登录 / 活跃 / 过期时间落在区间内），
     * 多列之间是 AND。无筛选时走 Redis 服务端分页；有筛选时只能分段扫描 + 应用层过滤
     * ——字段在 Hash 里，无法用 ZSet 建索引。
     *
     * @param array<string,string> $filters
     * @return array{total:int,list:array<int,array<string,mixed>>}
     */
    public static function paginate(
        array $filters = [],
        int $page = 1,
        int $limit = 15,
        string $sort = '',
        string $order = '',
    ): array {
        $page  = max(1, $page);
        $limit = max(1, $limit);

        $filters = self::normalizeFilters($filters);

        // 指定了可排序列：内存排序（Redis 无法按 Hash 字段排序）
        $field = self::SORTABLE[$sort] ?? '';
        if ($field !== '') {
            return self::paginateSorted($filters, $page, $limit, $field, $order === 'asc' ? 'asc' : 'desc');
        }

        if ($filters['text'] === [] && $filters['ranges'] === []) {
            return self::paginatePlain($page, $limit);
        }

        return self::paginateFiltered($filters, $page, $limit);
    }

    /**
     * 按指定列排序：全量扫描 → 过滤 → 排序 → 切片。
     *
     * 在线会话量级有限（且 `SCAN_BATCH` 分段拉取，不会一次性读全量），
     * 用内存排序换取「所有列都能排」是划算的；未指定排序时仍走服务端分页。
     *
     * @param array{text:array<string,string>,ranges:array<string,array{0:int,1:int}>} $filters
     * @return array<string, mixed>
     */
    private static function paginateSorted(
        array $filters,
        int $page,
        int $limit,
        string $field,
        string $dir,
    ): array {
        $matched = [];
        $orphans = self::scanAll(static function (string $jti, array $row) use ($filters, &$matched): void {
            if (self::match($row, $filters)) {
                $matched[] = self::decorate($jti, $row);
            }
        });
        self::dropOrphans($orphans);

        usort($matched, static function (array $left, array $right) use ($field, $dir): int {
            $a = $left[$field] ?? '';
            $b = $right[$field] ?? '';
            $cmp = is_numeric($a) && is_numeric($b)
                ? ((float)$a <=> (float)$b)
                : strcmp((string)$a, (string)$b);

            return $dir === 'asc' ? $cmp : -$cmp;
        });

        return ['total' => count($matched), 'list' => array_slice($matched, ($page - 1) * $limit, $limit)];
    }

    /**
     * 归一化列头筛选：文本字段去掉空值，时间字段归一成 Unix 时间戳区间。
     *
     * @param array<string,mixed> $filters
     * @return array{text:array<string,string>,ranges:array<string,array{0:int,1:int}>}
     */
    private static function normalizeFilters(array $filters): array
    {
        $text = [];
        foreach (self::FILTER_FIELDS as $field) {
            $value = trim((string)($filters[$field] ?? ''));
            if ($value !== '') {
                $text[$field] = $value;
            }
        }

        $ranges = [];
        foreach (self::RANGE_FIELDS as $prefix => $hashKey) {
            $from = self::timestamp($filters[$prefix . '_start'] ?? null, false);
            $to   = self::timestamp($filters[$prefix . '_end'] ?? null, true);
            if ($from > 0 || $to > 0) {
                $ranges[$hashKey] = [$from, $to];
            }
        }

        return ['text' => $text, 'ranges' => $ranges];
    }

    /**
     * 时间范围入参 → Unix 时间戳；空值 / 解析失败返回 0（表示该侧不限制）。
     *
     * 前端下发 `Y-m-d H:i:s`（选择器统一带时分秒），这里兼容纯日期写法：
     * 只给到日期时，起始补 00:00:00、结束补 23:59:59，保证按天筛选覆盖当天全天。
     */
    private static function timestamp(mixed $raw, bool $isEnd): int
    {
        $value = trim((string)($raw ?? ''));
        if ($value === '') {
            return 0;
        }

        if (preg_match('/\d{1,2}:\d{2}/', $value) !== 1) {
            $value .= $isEnd ? ' 23:59:59' : ' 00:00:00';
        }

        $parsed = strtotime($value);

        return $parsed === false ? 0 : $parsed;
    }

    /** 在线会话总数（近似：含少量待清理的过期索引，由 `prune()` 定期收敛） */
    public static function count(): int
    {
        try {
            return (int)Redis::zCard(self::indexKey());
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * 去重后的在线用户数：同一账号多端登录只算 1 个。
     *
     * 与 `count()`（会话数）不同，工作台「在线用户」卡片要的是**人数**不是会话数。
     * 需要扫一遍会话明细取 `user_id` 去重 —— 在线量级有限，全量扫描可接受；
     * 僵尸会话（明细已过期、索引残留）不计入，并顺手摘掉索引里的残留成员。
     */
    public static function countUsers(): int
    {
        $users   = [];
        $orphans = self::scanAll(static function (string $jti, array $row) use (&$users): void {
            $userId = (int)($row['user_id'] ?? 0);
            if ($userId > 0) {
                $users[$userId] = true;
            }
        });
        self::dropOrphans($orphans);

        return count($users);
    }

    /**
     * 当前有在线会话的用户 ID（去重）。
     *
     * 实时推送只推给这些人：给全库用户各写一条没人读的 Redis 列表，等于用推送制造垃圾。
     * 与 `countUsers()` 同口径（顺手摘掉索引里的僵尸成员）。
     *
     * @return array<int,int>
     */
    public static function onlineUserIds(): array
    {
        $users   = [];
        $orphans = self::scanAll(static function (string $jti, array $row) use (&$users): void {
            $userId = (int)($row['user_id'] ?? 0);
            if ($userId > 0) {
                $users[$userId] = true;
            }
        });
        self::dropOrphans($orphans);

        return array_map('intval', array_keys($users));
    }

    /**
     * 清理已过期（明细键已消失）的索引成员。
     *
     * 分两步，避免每轮定时都对着整个索引逐条 EXISTS（1000 在线 = 1000 次往返）：
     *   1. **按分数整段删**：score 是最后活跃时间，明细 Hash 的 TTL 就是「最后活跃 + 令牌有效期」，
     *      因此 score 早于 `now - ttl - 60` 的成员必然已过期，`ZREMRANGEBYSCORE` 一次往返搞定；
     *   2. **兜底逐条探活**：主动登出等路径删掉了明细、但 `zRem` 失败会留下「有索引无明细」的
     *      成员，这些只能靠 EXISTS 发现。单轮最多检查 `PRUNE_MAX_CHECKS` 条，剩下的下一轮继续
     *      （5 分钟一次，残留本来就极少）。
     *
     * @return int 清理条数
     */
    public static function prune(): int
    {
        $key     = self::indexKey();
        $removed = self::pruneExpiredByScore($key);

        $start    = 0;
        $checked  = 0;
        $toRemove = [];

        while ($checked < self::PRUNE_MAX_CHECKS) {
            try {
                $members = Redis::zRange($key, $start, $start + self::SCAN_BATCH - 1);
            } catch (Throwable) {
                break;
            }

            if (!is_array($members) || $members === []) {
                break;
            }

            foreach ($members as $jti) {
                $jti = (string)$jti;
                $checked++;
                try {
                    if (!Redis::exists(self::SESSION_PREFIX . $jti)) {
                        $toRemove[] = $jti;
                    }
                } catch (Throwable) {
                    break 2;
                }
            }

            if (count($members) < self::SCAN_BATCH) {
                break;
            }
            $start += self::SCAN_BATCH;
        }

        foreach ($toRemove as $jti) {
            try {
                $removed += (int)Redis::zRem($key, $jti);
            } catch (Throwable) {
                // 忽略
            }
        }

        return $removed;
    }

    /**
     * 按「必然过期」的分数区间整段删除索引成员。
     *
     * 明细 Hash 的过期时刻 = 最后活跃 + 令牌有效期（`touch()` / `writeRow()` 都是这么写的），
     * 所以 score 早于该阈值的成员一定已经过期，不需要逐条 `EXISTS` 确认。
     * 多留 60 秒余量，避免边界上的成员被误删（误删也只是少一条列表记录，不影响鉴权）。
     */
    private static function pruneExpiredByScore(string $key): int
    {
        try {
            $cutoff = time() - TokenService::ttl() - 60;

            return (int)Redis::zRemRangeByScore($key, '-inf', (string)max(0, $cutoff));
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * 无关键字：Redis 服务端分页。命中本页的过期成员顺手从索引摘掉。
     *
     * @return array<string, mixed>
     */
    private static function paginatePlain(int $page, int $limit): array
    {
        $offset = ($page - 1) * $limit;

        try {
            $key     = self::indexKey();
            $total   = (int)Redis::zCard($key);
            $members = Redis::zRevRange($key, $offset, $offset + $limit - 1);
        } catch (Throwable) {
            return ['total' => 0, 'list' => []];
        }

        if (!is_array($members) || $members === []) {
            return ['total' => $total, 'list' => []];
        }

        [$list, $orphans] = self::hydrate($members);
        // 摘掉本页读到的僵尸成员，并从总数里扣掉，避免「共 N 条」比列表实际行数多
        $total = max(0, $total - self::dropOrphans($orphans));

        return ['total' => $total, 'list' => $list];
    }

    /**
     * 有筛选：分段扫描 + 应用层过滤（字段在 Hash 里，无法用 ZSet 建索引），顺手清僵尸索引。
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private static function paginateFiltered(array $filters, int $page, int $limit): array
    {
        $offset  = ($page - 1) * $limit;
        $matched = [];

        $orphans = self::scanAll(static function (string $jti, array $row) use ($filters, &$matched): void {
            if (self::match($row, $filters)) {
                $matched[] = self::decorate($jti, $row);
            }
        });
        self::dropOrphans($orphans);

        $total = count($matched);

        return ['total' => $total, 'list' => array_slice($matched, $offset, $limit)];
    }
}
