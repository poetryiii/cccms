<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use Throwable;
use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PasswordPolicy;
use plugin\cccms\support\RelationSync;
use plugin\cccms\support\UserContext;

/**
 * 用户管理：越权护栏（超管、受保护账号、可见范围、密码强度、身份快照）。
 *
 * 所有写操作都要先过这里拿 `scopedIds()` / `protectedIds()`；
 * 绕过它的批量接口能把超管一起禁用。
 *
 * 由 `UserLogic` 组合。
 */
trait UserGuardTrait
{
    /**
     * 该用户是否持有超管角色。
     */
    private static function isSuperUser(int $id): bool
    {
        $roleIds = array_map('intval', UserRole::where('user_id', $id)->column('role_id'));

        return $roleIds !== []
            && Role::withoutGlobalScope()->whereIn('id', $roleIds)->where('code', 'super_admin')->count() > 0;
    }

    /**
     * 超管账号的写保护：**只有超管能改超管**。
     *
     * 与 `delete()` 不同的是这里放行超管本人 —— 否则超管之间互相改密码 / 交接账号
     * 就没有任何合法路径了（删除仍然完全不放开）。
     */
    private static function assertSuperTargetAllowed(int $id, UserContext $operator): void
    {
        if ($operator->superAdmin) {
            return;
        }
        if (self::isSuperUser($id)) {
            throw new ApiException(I18n::t('user.cannot_operate_super'), ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * 当前数据范围内实际可见的 id（越权与不存在的 id 都会落选）。
     *
     * @param  int[] $ids
     * @return int[]
     */
    private static function scopedIds(array $ids): array
    {
        $ids = RelationSync::ids($ids);
        if ($ids === []) {
            return [];
        }

        return array_map('intval', User::newScopedQuery()->whereIn('id', $ids)->column('id'));
    }

    /**
     * 从给定 id 中挑出「受保护、不允许批量禁用 / 删除」的那些（自己 + 超管）。
     *
     * @param  int[] $ids
     * @return int[]
     */
    private static function protectedIds(array $ids, UserContext $operator): array
    {
        if ($ids === []) {
            return [];
        }

        $superRoleIds = Role::withoutGlobalScope()->where('code', 'super_admin')->column('id');
        $superIds = $superRoleIds === []
            ? []
            : array_map('intval', UserRole::whereIn('role_id', $superRoleIds)->whereIn('user_id', $ids)->column('user_id'));

        $protected = $superIds;
        if (in_array($operator->id, $ids, true)) {
            $protected[] = $operator->id;
        }

        return array_values(array_unique($protected));
    }

    /**
     * 单条记录的数据范围校验。
     *
     * 「查不到」与「不存在」在响应上要区分开：越权给 403，而不是伪装成 404。
     * 范围本身由 User 模型的全局作用域注入（与控制器传入的 `$request->user` 一致）。
     */
    private static function assertInScope(int $id): void
    {
        if (User::newScopedQuery()->where('id', $id)->count() === 0) {
            throw new ApiException(I18n::t('user.no_permission_operate'), ErrorCode::NO_PERMISSION);
        }
    }

    /**
     * 存在性校验：必须看到**全量**数据（含其他部门、含回收站），显式跳出数据权限。
     */
    private static function assertExists(int $id): void
    {
        if (!User::withoutGlobalScope()->where('id', $id)->find()) {
            throw new ApiException(I18n::t('user.not_found'), ErrorCode::USER_NOT_FOUND);
        }
    }

    /**
     * 密码强度校验：策略见 PasswordPolicy。
     *
     * 传入身份信息是为了拒绝「密码包含用户名/昵称/邮箱」这类可猜口令；
     * 调用点能拿到多少就传多少（重置密码时只有用户 id，需从库里补身份）。
     *
     * @param array<string,mixed> $identity
     */
    private static function assertPassword(string $password, array $identity = []): void
    {
        PasswordPolicy::assertValid($password, $identity);
    }

    /**
     * 组装密码策略所需的身份信息（用户名 / 昵称 / 邮箱）。
     *
     * 表单提交的改动尚未落库，所以**入参优先**；入参没带的字段再用库里的存量值补齐
     * （重置密码接口只传 id，全靠这一步）。查库失败时不阻断，退化为「只校验纯口令强度」。
     *
     * @param array<string,mixed> $data 待写入的数据（优先取其中的身份字段）
     * @return array<string,string>
     */
    private static function identityOf(int $id, array $data = []): array
    {
        $identity = [
            'username' => trim((string)($data['username'] ?? '')),
            'nickname' => trim((string)($data['nickname'] ?? '')),
            'email'    => trim((string)($data['email'] ?? '')),
        ];

        if ($id <= 0 || ($identity['username'] !== '' && $identity['nickname'] !== '' && $identity['email'] !== '')) {
            return $identity;
        }

        try {
            $row = User::withoutGlobalScope()
                ->field(['username', 'nickname', 'email'])
                ->where('id', $id)
                ->find();
        } catch (Throwable) {
            return $identity;
        }

        foreach (['username', 'nickname', 'email'] as $key) {
            if ($identity[$key] === '') {
                $identity[$key] = trim((string)($row[$key] ?? ''));
            }
        }

        return $identity;
    }
}
