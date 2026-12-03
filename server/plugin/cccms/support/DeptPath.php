<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;

/**
 * 部门层级路径（materialized path，序号 5）。
 *
 * 为什么需要它：此前算「本部门及以下」只能把 `sys_dept` 整棵树的 `id => parent_id`
 * 读进内存再 BFS 展开 —— 部门上千个时，**每一次**数据范围判定都要付一次全表读 + 全表遍历。
 * `path` 列把层级压成一条前缀（`1/3/12`），下级查询就是一次 `LIKE '1/3/%'` 的索引前缀匹配。
 *
 * 约定：
 *   - 分隔符固定 `/`，首尾不带分隔符；根部门就是自己的 id（`3`）；
 *   - 路径只由 id 组成，**不含租户**：id 全局唯一，前缀天然不会跨租户；
 *   - 路径是派生数据，唯一写入方是 `DeptLogic`（新增 / 移动）。任何地方都不要手写 path。
 */
final class DeptPath
{
    public const SEP = '/';

    /** 取某部门的路径；不存在或未回填（旧数据）返回空串 */
    public static function of(int $id): string
    {
        if ($id <= 0) {
            return '';
        }

        return (string)Db::name('dept')->where('id', $id)->value('path');
    }

    /**
     * 由父部门路径推出本部门路径（父为 0 = 根部门）。
     *
     * 父部门路径为空（旧数据未回填 / 父已删）时退化为「以自己为根」，
     * 保证 path 至少能定位自己，不会写入 `/12` 这种非法前缀。
     */
    public static function child(int $parentId, int $id): string
    {
        $parent = $parentId > 0 ? self::of($parentId) : '';

        return $parent === '' ? (string)$id : $parent . self::SEP . $id;
    }

    /**
     * 给定部门集合 → 自身 + 所有后代。
     *
     * 一次前缀查询搞定（起始部门 path 用 `IN` 取回，再按 `path = p OR path LIKE 'p/%'` 过滤）。
     * 没有 path 的起始部门（迁移回填前的旧行）仍走父子表 BFS：宁可慢一次，也不能漏掉下级，
     * 漏掉即等于「本部门及以下」悄悄退化成「本部门」—— 是数据越权，不是性能问题。
     *
     * @param array<int,mixed> $ids
     * @return int[]
     */
    public static function subtreeIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $paths = Db::name('dept')
            ->whereIn('id', $ids)
            ->where('path', '<>', '')
            ->column('path');
        $paths = array_values(array_unique(array_filter(
            array_map('strval', (array)$paths),
            static fn (string $path): bool => $path !== ''
        )));

        $result = [];
        if ($paths !== []) {
            $query = Db::name('dept')->where(static function ($group) use ($paths): void {
                foreach ($paths as $path) {
                    $group->whereOr('path', $path)->whereOr('path', 'like', $path . self::SEP . '%');
                }
            });
            $result = array_map('intval', (array)$query->column('id'));
        }

        // 没有 path 的起始部门：用父子表兜底（只对这几条，不再整表遍历）
        $covered = [];
        foreach ($paths as $path) {
            // 根部门路径没有分隔符，`strrpos` 返回 false —— 直接 (int) 会得到 0，
            // 再 substr(.., 1) 就把 id 的首位吃掉了（"5" → ""）
            $pos = strrpos($path, self::SEP);
            $covered[] = (int)($pos === false ? $path : substr($path, $pos + 1));
        }
        $missing = array_values(array_diff($ids, $covered, array_unique($result)));
        if ($missing !== []) {
            $parents = Db::name('dept')->column('parent_id', 'id');
            foreach (Tree::subtreeIds((array)$parents, $missing) as $id) {
                $result[] = (int)$id;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * 移动部门后批量改写后代路径：把 `$oldPrefix/...` 前缀替换成 `$newPrefix/...`。
     *
     * 一条 UPDATE 完成（`CONCAT(新前缀, SUBSTRING(path, 旧前缀长度 + 1))`），
     * 逐行改会在「上千个下级部门移动」时拖成几百次往返。
     *
     * @return int 受影响行数
     */
    public static function rebase(string $oldPrefix, string $newPrefix): int
    {
        if ($oldPrefix === '' || $oldPrefix === $newPrefix) {
            return 0;
        }

        // 路径只由数字与 `/` 组成（上游由 id 派生），拼进 SQL 不存在注入面；
        // 这里仍显式校验一次，防止将来有人把用户输入接到 path 上。
        if (preg_match('#^\d+(/\d+)*$#', $oldPrefix) !== 1 || preg_match('#^\d+(/\d+)*$#', $newPrefix) !== 1) {
            return 0;
        }

        $offset = strlen($oldPrefix) + 1;

        return (int)Db::name('dept')
            ->where('path', 'like', $oldPrefix . self::SEP . '%')
            ->update([
                // SUBSTRING 从第 offset 位开始，正好吃掉旧前缀（含分隔符前的最后一个 id）
                'path' => Db::raw("CONCAT('" . $newPrefix . "', SUBSTRING(path, " . $offset . '))'),
            ]);
    }
}
