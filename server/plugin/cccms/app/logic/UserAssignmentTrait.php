<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\Dept;
use plugin\cccms\app\model\Post;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserDept;
use plugin\cccms\app\model\UserPost;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\I18n;
use plugin\cccms\support\RelationSync;
use plugin\cccms\support\UniqueGuard;
use plugin\cccms\support\UserContext;

/**
 * 用户管理：角色 / 部门 / 岗位关联同步与租户归属校验。
 *
 * 关联表用「传了哪个键就整体替换哪个关联」的语义，
 * 未提交的键保持原样 —— 前端少传一个字段不该清空已有绑定。
 *
 * 由 `UserLogic` 组合。
 */
trait UserAssignmentTrait
{
    /**
     * @param array<int, int> $deptIds
     * @param array<int, int> $postIds
     * @param array<int, int> $roleIds
     * @param UserContext     $operator 授权力上限的判定身份（不能是 null，否则等于放行）
     */
    private static function assign(int $userId, array $roleIds, array $deptIds, array $postIds, UserContext $operator): void
    {
        self::assignRoles($userId, $roleIds, $operator);
        self::assignDepts($userId, $deptIds);
        self::assignPosts($userId, $postIds);
    }

    /**
     * 分配角色：除了「同租户存在」，还要过授权力上限。
     *
     * 少了后面那一步，有 `cccms:user:save` / `cccms:user:update` 的人就能把
     * `super_admin` 角色挂到自己身上 —— 权限缓存写入后立刻失效，下次请求即提权成功。
     *
     * @param array<int, int> $roleIds
     */
    private static function assignRoles(int $userId, array $roleIds, UserContext $operator): void
    {
        self::assertOwnedInTenant(Role::class, $roleIds, 'user.label_role');
        GrantGuard::assertRoleAssignable($operator, $roleIds);
        self::syncRoles($userId, $roleIds);
    }

    /** @param array<int, int> $deptIds */
    private static function assignDepts(int $userId, array $deptIds): void
    {
        self::assertOwnedInTenant(Dept::class, $deptIds, 'user.label_dept');
        self::syncDepts($userId, $deptIds);
    }

    /** @param array<int, int> $postIds */
    private static function assignPosts(int $userId, array $postIds): void
    {
        self::assertOwnedInTenant(Post::class, $postIds, 'user.label_post');
        self::syncPosts($userId, $postIds);
    }

    // ---- 关联写入 ----
    // 三个维度（角色 / 部门 / 岗位）走同一个 RelationSync：批量分配时
    // 「整批用户 × 一次 DELETE + 一次 insertAll」，单用户编辑时退化为「1 × N」，
    // 语义与往返次数都不必各写一份。

    /**
     * @param int[] $userIds
     * @param int[] $roleIds
     */
    private static function bulkSyncRoles(array $userIds, array $roleIds): void
    {
        // @write-guard-ignore 写库由 RelationSync 完成，落库列只有 user_id / role_id 两个常量
        RelationSync::replace(UserRole::class, 'user_id', 'role_id', $userIds, $roleIds);
    }

    /**
     * @param array<int, int> $deptIds
     * @param array<int, int> $userIds
     * @param array<int, int> $userIds
     */
    private static function bulkSyncDepts(array $userIds, array $deptIds): void
    {
        // @write-guard-ignore 同上：列名在 RelationSync 调用处固定，不接受任意键
        RelationSync::replace(UserDept::class, 'user_id', 'dept_id', $userIds, $deptIds);
    }

    /**
     * @param array<int, int> $postIds
     * @param array<int, int> $userIds
     * @param array<int, int> $userIds
     */
    private static function bulkSyncPosts(array $userIds, array $postIds): void
    {
        // @write-guard-ignore 同上：列名在 RelationSync 调用处固定，不接受任意键
        RelationSync::replace(UserPost::class, 'user_id', 'post_id', $userIds, $postIds);
    }

    /**
     * 纯写入：删除旧关联 + 批量插入（归属校验由调用方负责，避免批量分配时 N+1）
     *
     * @param int[] $roleIds
     */
    private static function syncRoles(int $userId, array $roleIds): void
    {
        // @write-guard-ignore 写库在 RelationSync 内完成，落库列固定为 user_id / role_id
        RelationSync::replace(UserRole::class, 'user_id', 'role_id', [$userId], $roleIds);
    }

    /** @param int[] $deptIds */
    private static function syncDepts(int $userId, array $deptIds): void
    {
        // @write-guard-ignore 写库在 RelationSync 内完成，落库列固定为 user_id / dept_id
        RelationSync::replace(UserDept::class, 'user_id', 'dept_id', [$userId], $deptIds);
    }

    /** @param int[] $postIds */
    private static function syncPosts(int $userId, array $postIds): void
    {
        // @write-guard-ignore 写库在 RelationSync 内完成，落库列固定为 user_id / post_id
        RelationSync::replace(UserPost::class, 'user_id', 'post_id', [$userId], $postIds);
    }

    /**
     * 校验被引用的角色 / 部门 / 岗位都存在于**当前租户**内。
     *
     * 关联表（sys_user_role / sys_user_dept / sys_user_post）是平台级的，没有 tenant_id 列，
     * 无法靠列隔离，因此必须在写关联前挡住跨租户引用 ——
     * 否则 A 租户的管理员只要猜到 id，就能把 B 租户的角色挂到自己人身上（提权）。
     *
     * 查询走 `newScopedQuery()`：带租户作用域，跨租户的 id 自然查不到。
     *
     * @param class-string $model
     * @param array<int,mixed> $ids
     */
    private static function assertOwnedInTenant(string $model, array $ids, string $labelKey): void
    {
        $ids = RelationSync::ids($ids);
        if ($ids === []) {
            return;
        }

        $found = array_map('intval', $model::newScopedQuery()->whereIn('id', $ids)->column('id'));
        if (count($found) !== count($ids)) {
            throw new ApiException(I18n::t('user.ref_not_in_tenant', ['label' => I18n::t($labelKey)]), ErrorCode::PARAM_INVALID);
        }
    }

    private static function assertUniqueUsername(string $username, int $excludeId): void
    {
        if ($username === '') {
            throw new ApiException(I18n::t('user.username_required'), ErrorCode::PARAM_INVALID);
        }

        UniqueGuard::assertFree(
            User::class,
            'username',
            $username,
            $excludeId,
            'user.username_exists',
            'user.username_in_trash',
            ['username' => $username],
            ErrorCode::USERNAME_EXISTS
        );
    }

    /**
     * 取出并移除关联数组字段。
     *
     * @param array<string, mixed> $data
     * @return array<int,mixed>|null null = 键未提供（更新时表示「不改动」）；数组 = 已提供（空数组 = 清空）
     */
    private static function pull(array &$data, string $key): ?array
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }
        $value = $data[$key];
        unset($data[$key]);
        return is_array($value) ? array_values($value) : [];
    }
}
