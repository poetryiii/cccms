<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\RoleNode;

/**
 * 授权力上限：防「角色管理员把自己提成超管」。
 *
 * ## 为什么需要
 *
 * `cccms:role:update` / `cccms:user:update` / `cccms:role:member_add` 这几类节点本身就在改
 * 「谁能做什么」。若不给它们设上限，它们就等价于超管：
 *
 *   - 勾任意节点 → 给自己所属角色补上 `cccms:user:*`、`cccms:terminal:*`；
 *   - 改 `data_scope` → 从「仅本人」直接跳到「全部数据」；
 *   - 分配角色 → 直接把 `super_admin` 挂到自己身上。
 *
 * 权限缓存（`PermissionCache::bump`）在写入后立即失效，下一次请求就能生效 ——
 * 也就是说这条越权路径没有任何延迟、也不需要重启。
 *
 * ## 三条判定（非超管）
 *
 *   1. **节点**：只能授予自己已拥有的 slug（`UserContext::$permissions` 精确成员）；
 *      平台级前缀（`cccms:tenant`）一律拒绝，即使持有也不许转授。
 *   2. **档位**：只能授予**不宽于**自身的档位。档位数值越大越窄（1 全部 … 4 仅本人）；
 *      5（自定义）没有预设基线、没配规则即无权限，只会收窄，因此不设限。
 *   3. **角色**：不得分配 `super_admin`；被分配角色（含继承来的祖先节点）的节点必须 ⊆ 自身。
 *
 * 超管一律直通 —— 与 `CheckAuth`、`UserContext::hasPermission` 同一口径，
 * 避免出现「超管自己也被自己的护栏挡住」的死锁。
 */
final class GrantGuard
{
    /**
     * 平台级节点前缀：只有**平台租户**可授予。
     *
     * 唯一事实来源是 `PlatformNodes::PREFIXES`（菜单 / 授权 / 执行闸 / doctor 四处共用）；
     * 这里保留一个别名常量，避免其它插件引用本类常量时编译失败。
     */
    public const PLATFORM_ONLY_PREFIXES = PlatformNodes::PREFIXES;

    /** 自定义档：无预设基线，不构成扩权 */
    private const SCOPE_CUSTOM = 5;

    /** 合法档位 */
    private const SCOPES = [1, 2, 3, 4, 5];

    /** 继承链遍历上限（与 `AuthService::effectiveRoleIds` 一致） */
    private const MAX_DEPTH = 5;

    /** 错误文案里列出的节点/角色个数上限（避免把上百个 slug 塞进响应体） */
    private const PREVIEW_LIMIT = 5;

    /**
     * 节点授予上限。
     *
     * @param array<int|string> $nodes 待写入 `sys_role_node` 的节点
     */
    public static function assertNodes(UserContext $op, array $nodes): void
    {
        if ($op->isSuperAdmin()) {
            return;
        }

        $denied = [];
        foreach (self::nodeList($nodes) as $node) {
            if (self::isPlatformOnly($node) || !in_array($node, $op->permissions, true)) {
                $denied[] = $node;
            }
        }

        if ($denied !== []) {
            throw new ApiException(
                I18n::t('role.grant_nodes_exceeded', ['nodes' => self::preview($denied)]),
                ErrorCode::NO_PERMISSION
            );
        }
    }

    /**
     * 档位授予上限：非超管只能授予不宽于自身的档位。
     */
    public static function assertScope(UserContext $op, int $scope): void
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new ApiException(I18n::t('role.scope_invalid'), ErrorCode::PARAM_INVALID);
        }

        if ($op->isSuperAdmin() || $scope === self::SCOPE_CUSTOM) {
            return;
        }

        if ($scope < DataScope::effectiveScope($op)) {
            throw new ApiException(I18n::t('role.grant_scope_exceeded'), ErrorCode::NO_PERMISSION);
        }
    }

    /**
     * 按模块档位（`sys_role.data_scope_map`）的授予上限。
     *
     * 映射里每个值都是一次「档位授予」，必须逐个过 `assertScope` ——
     * 否则绕开单值档位、直接写 `{"order_*": 1}` 就能把某个模块放大到全部数据。
     *
     * @param array<string,int> $map
     */
    public static function assertScopeMap(UserContext $op, array $map): void
    {
        foreach ($map as $scope) {
            self::assertScope($op, (int)$scope);
        }
    }

    /**
     * 角色分配上限：不得分配超管角色，也不得分配权限高于自身的角色。
     *
     * @param array<int|string> $roleIds
     */
    public static function assertRoleAssignable(UserContext $op, array $roleIds): void
    {
        if ($op->isSuperAdmin()) {
            return;
        }

        foreach (self::idList($roleIds) as $roleId) {
            $code = (string)Role::withoutGlobalScope()->where('id', $roleId)->value('code');
            if ($code === 'super_admin') {
                throw new ApiException(I18n::t('role.grant_super_forbidden'), ErrorCode::NO_PERMISSION);
            }

            $denied = [];
            foreach (self::roleNodes($roleId) as $node) {
                // 平台级节点即使自己碰巧持有，也不能转授（与 assertNodes 同口径）
                if (self::isPlatformOnly($node) || !in_array($node, $op->permissions, true)) {
                    $denied[] = $node;
                }
            }
            if ($denied !== []) {
                throw new ApiException(
                    I18n::t('role.grant_role_exceeded', ['nodes' => self::preview($denied)]),
                    ErrorCode::NO_PERMISSION
                );
            }
        }
    }

    /**
     * 角色本身是否「可被操作」（改 / 删 / 复制）。
     *
     * 与 `assertRoleAssignable` 共用一套判定：非超管不能动权限比自己高的角色，
     * 否则「删掉权限更高的角色」等同于一次拒绝服务式提权。
     */
    public static function assertRoleOperable(UserContext $op, int $roleId): void
    {
        if ($op->isSuperAdmin()) {
            return;
        }

        $code = (string)Role::withoutGlobalScope()->where('id', $roleId)->value('code');
        if ($code === 'super_admin') {
            throw new ApiException(I18n::t('role.super_only'), ErrorCode::NO_PERMISSION);
        }

        self::assertRoleAssignable($op, [$roleId]);
    }

    /**
     * 角色（含继承）的有效节点。
     *
     * 必须含祖先：`AuthService::permissions()` 就是拿「直连 + 祖先」的 role_node 并集去比对的，
     * 只比自身节点会漏判「子角色继承了一个高权限父角色」。
     *
     * @return list<string>
     */
    private static function roleNodes(int $roleId): array
    {
        $nodes   = [];
        $current = $roleId;

        for ($depth = 0; $current > 0 && $depth <= self::MAX_DEPTH; $depth++) {
            $nodes = array_merge(
                $nodes,
                array_map('strval', RoleNode::where('role_id', $current)->column('node'))
            );
            // 防环：历史数据里可能存在 parent_id 环，靠深度上限兜住
            $current = (int)Role::withoutGlobalScope()->where('id', $current)->value('parent_id');
        }

        return array_values(array_unique($nodes));
    }

    private static function isPlatformOnly(string $node): bool
    {
        return PlatformNodes::isPlatformOnly($node);
    }

    /** @param array<int|string> $nodes @return list<string> */
    private static function nodeList(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $node = trim((string)$node);
            if ($node !== '') {
                $out[] = $node;
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array<int|string> $ids @return list<int> */
    private static function idList(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[] = $id;
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array<int,string> $items */
    private static function preview(array $items): string
    {
        $head = array_slice($items, 0, self::PREVIEW_LIMIT);

        return implode(', ', $head) . (count($items) > self::PREVIEW_LIMIT ? ' …' : '');
    }
}
