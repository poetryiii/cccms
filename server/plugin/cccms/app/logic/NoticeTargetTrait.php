<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\NoticeTarget;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserDept;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\DeptPath;
use plugin\cccms\support\Tree;

/**
 * 通知：目标范围展开与同步（人 / 部门子树 / 角色 → 用户ID）。
 *
 * 部门与角色都要**展开成用户ID**再落库：只存部门ID的话，人员调动后
 * 历史通知的可见性会跟着变，用户会觉得「昨天还能看的公告今天没了」。
 *
 * 由 `NoticeLogic` 组合。
 */
trait NoticeTargetTrait
{
    /**
     * 该公告的「应读用户」集合（报表用，与阅读侧同口径）。
     *
     * @param array<string, mixed> $notice
     * @return array<int, int|string>
     */
    private static function targetUserIds(array $notice): array
    {
        $scope    = (int)($notice['scope'] ?? 0);
        $noticeId = (int)$notice['id'];

        if ($scope === 0) {
            // 「应读用户」= 全量启用用户，与**操作者的数据范围无关**：
            // 公告是广播给全站的，报表口径必须覆盖所有人，否则回执统计会凭空少人。
            // 因此显式跳出数据权限（withoutGlobalScope），逃生口在此处可见且有必要。
            return array_map('intval', User::withoutGlobalScope()->column('id'));
        }

        $ids = array_map('intval', NoticeTarget::where('notice_id', $noticeId)->column('target_id'));
        if ($ids === []) {
            return [];
        }

        if ($scope === 3) {
            return $ids;   // 指定用户
        }

        if ($scope === 2) {
            // 指定角色：该角色及其后代角色下的用户
            $roles = self::roleSubtreeIds($ids);

            return array_map('intval', UserRole::whereIn('role_id', $roles)->column('user_id'));
        }

        // scope === 1：指定部门（含下级）
        $depts = self::deptSubtree($ids);

        return array_map('intval', UserDept::whereIn('dept_id', $depts)->column('user_id'));
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     *
     * @return list<array<string, int|string>>
     */
    private static function readRows(array $rows): array
    {
        $userIds = array_map('intval', array_column($rows, 'user_id'));
        // 回执明细要显示「谁读了」，必须是全量用户信息：
        // 若按操作者的数据范围收窄，范围外的已读人会被显示成空白，报表即失真。
        $nick    = $userIds === [] ? [] : User::withoutGlobalScope()->whereIn('id', $userIds)->column('nickname', 'id');
        $name    = $userIds === [] ? [] : User::withoutGlobalScope()->whereIn('id', $userIds)->column('username', 'id');

        $out = [];
        foreach ($rows as $row) {
            $uid    = (int)$row['user_id'];
            $out[] = [
                'user_id'   => $uid,
                'username'  => (string)($name[$uid] ?? ''),
                'nickname'  => (string)($nick[$uid] ?? ''),
                'read_time' => (string)($row['read_time'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param array<int,int> $userIds
     *
     * @return list<array<string, int|string>>
     */
    private static function userRows(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $out = [];
        foreach (User::withoutGlobalScope()->whereIn('id', $userIds)->field('id,username,nickname,status')->select()->toArray() as $row) {
            $out[] = [
                'user_id'   => (int)$row['id'],
                'username'  => (string)$row['username'],
                'nickname'  => (string)$row['nickname'],
                'read_time' => '',
            ];
        }

        return $out;
    }

    /**
     * 我所属部门及其所有下级。
     *
     * @return array<int, int|string>
     */
    private static function userDeptSubtree(int $userId): array
    {
        $deptIds = array_map('intval', UserDept::where('user_id', $userId)->column('dept_id'));

        return self::deptSubtree($deptIds);
    }

    /**
     * 部门子树展开：给定部门 + 其所有下级部门。
     *
     * @param array<int, int> $ids
     * @return array<int, int|string>
     */
    private static function deptSubtree(array $ids): array
    {
        // 子树展开走 path 前缀匹配：不再把完整部门树读进内存；
        // 起始部门本身按 id 取，父级在不在可见集合里都不影响结果
        return DeptPath::subtreeIds($ids);
    }

    /**
     * 角色子树展开：给定角色 + 其所有后代角色。
     *
     * @param array<int, int> $ids
     * @return array<int, int|string>
     */
    private static function roleSubtreeIds(array $ids): array
    {
        return Tree::subtreeIds(Role::withoutGlobalScope()->column('parent_id', 'id'), $ids);
    }

    /** @param array<int, int> $targetIds */
    private static function syncTargets(int $noticeId, int $scope, array $targetIds): void
    {
        NoticeTarget::where('notice_id', $noticeId)->delete();
        if ($scope === 0 || $targetIds === []) {
            return;
        }

        $type = self::SCOPE_TYPES[$scope] ?? 'user';
        $rows = [];
        foreach ($targetIds as $targetId) {
            $rows[] = [
                'notice_id'   => $noticeId,
                'target_type' => $type,
                'target_id'   => $targetId,
            ];
        }
        NoticeTarget::insertAll($rows);
    }

    private static function normalizeScope(mixed $scope): int
    {
        $scope = (int)$scope;

        return in_array($scope, [0, 1, 2, 3], true) ? $scope : 0;
    }

    /** @return array<int,int> */
    private static function normalizeTargetIds(int $scope, mixed $targetIds): array
    {
        if ($scope === 0 || !is_array($targetIds)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $targetIds),
            static fn ($id) => $id > 0
        )));
    }
}
