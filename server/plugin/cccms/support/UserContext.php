<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/** 当前登录用户上下文，挂载在 $request->user 上。 */
final class UserContext
{
    /**
     * @param array<int,string> $roles
     * @param array<int,string> $permissions
     */
    public function __construct(
        public readonly int    $id,
        public readonly string $username,
        public readonly string $nickname = '',
        public readonly bool   $superAdmin = false,
        public readonly array  $roles = [],
        public readonly array  $permissions = [],
        public readonly string $avatar = '',
        /** 是否需要先改密（默认账号首登 / 管理员重置密码后） */
        public readonly bool   $mustChangePassword = false,
        /**
         * 只读身份：用户所有有效角色都标了 `is_readonly`。
         *
         * 与 `permissions` 正交 —— 权限节点决定「能对哪些资源动手」，
         * 这个标记决定「一律不动手」。`CheckAuth` 是唯一执行闸。
         */
        public readonly bool   $readOnly = false,
    ) {
    }

    public function isSuperAdmin(): bool
    {
        return $this->superAdmin;
    }

    /** 是否必须先改密（CheckLogin 据此拦截除改密外的接口） */
    public function mustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    public function hasPermission(string $slug): bool
    {
        return $this->superAdmin || in_array($slug, $this->permissions, true);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'username'           => $this->username,
            'nickname'           => $this->nickname,
            'avatar'             => $this->avatar,
            'super_admin'        => $this->superAdmin,
            'roles'              => $this->roles,
            'permissions'        => $this->permissions,
            // 前端据此在登录后直接跳改密页，而不是等第一个接口 403 再猜
            'must_change_password' => $this->mustChangePassword,
            'read_only'            => $this->readOnly,
        ];
    }
}
