<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\Model;

/**
 * 关联表整体替换（`user_role` / `user_dept` / `user_post` 这类「多对多」关系）。
 *
 * ## 为什么抽出来
 *
 * 三段逻辑完全同构，只是列名不同：先按归属批量删除，再按「归属 × 引用」笛卡尔积批量插入。
 * 复制三份的代价不是行数，而是**改语义时漏改**——例如给关系表加软删或审计字段，
 * 漏掉一处就会表现为「批量分配生效、单条编辑不生效」这种极难复现的缺陷。
 *
 * ## 语义
 *
 * 整体替换：调用方传了哪些引用，关系就变成哪些（空数组 = 清空）。
 * 归属校验（被引用的角色 / 部门 / 岗位是否在当前租户内）**不在这里做**：
 * 批量场景下它只该算一次，重复校验会变成 N+1。
 */
final class RelationSync
{
    /**
     * @param class-string<Model> $model    关系模型（如 UserRole::class）
     * @param string              $ownerKey 归属列（如 user_id）
     * @param string              $refKey   被引用列（如 role_id）
     * @param array<int,mixed>    $owners   归属 id 列表
     * @param array<int,mixed>    $refs     被引用 id 列表
     */
    public static function replace(string $model, string $ownerKey, string $refKey, array $owners, array $refs): void
    {
        $owners = self::ids($owners);
        if ($owners === []) {
            return;
        }

        // 先删后插：两者必须同事务（由调用方的 Db::transaction 保证），
        // 否则中途失败会留下「关系被清空但没有写回」的中间态
        $model::whereIn($ownerKey, $owners)->delete();

        $refs = self::ids($refs);
        if ($refs === []) {
            return;
        }

        $rows = [];
        foreach ($owners as $owner) {
            foreach ($refs as $ref) {
                $rows[] = [$ownerKey => $owner, $refKey => $ref];
            }
        }
        $model::insertAll($rows);
    }

    /**
     * 归一化 id 列表：转 int、去重、丢弃非正整数。
     *
     * 前端可能传字符串 / `null` / `0`（清空选择），也可能重复提交同一个 id；
     * 统一在这里收敛，避免每个调用点各写一遍 `array_map('intval', ...)`。
     *
     * @param  array<int,mixed> $ids
     * @return int[]
     */
    public static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
    }
}
