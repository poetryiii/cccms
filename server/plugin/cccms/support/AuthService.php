<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use think\facade\Db;

/**
 * 用户认证与权限解析（角色继承：子角色继承父角色）。
 *
 * 权限集合的缓存与失效见 `PermissionCache`：任何 RBAC 变更都必须调用
 * `PermissionCache::bump()`，否则缓存要等 TTL（300s）才过期。
 */
final class AuthService
{
    /**
     * 根据用户 ID 构建上下文；用户不存在 / 被禁用 / 已进回收站返回 null。
     *
     * 用户行**每请求实时查库**（保证禁用 / 删除用户立即 401，这是硬约束）；
     * 角色与权限集合走 `PermissionCache`（Redis + 版本号失效），RBAC 变更时立即作废。
     *
     * 任何一处异常都返回 null → 401 重新登录。
     */
    public static function buildContext(int $userId): ?UserContext
    {
        // 软删除的用户立即失效：禁用/删除后旧令牌下一次请求就 401。
        // 只取构建上下文所需的列，不把 password 哈希读进内存（每请求一次）。
        // `must_change_password` 与用户行同查：它是鉴权链上的一环，单独再查等于每请求多一条 SQL。
        $user = SoftDelete::apply(Db::name('user'))
            ->field(['id', 'status', 'username', 'nickname', 'avatar', 'must_change_password'])
            ->where('id', $userId)
            ->find();
        if (!$user || (int)$user['status'] !== 1) {
            return null;
        }

        $cached = PermissionCache::load($userId);
        if ($cached === null) {
            $cached = self::loadOrRebuild($userId, $user);
        }

        return new UserContext(
            id:           (int)$user['id'],
            username:     (string)$user['username'],
            nickname:     (string)$user['nickname'],
            superAdmin:   (bool)$cached['superAdmin'],
            roles:        (array)$cached['roles'],
            permissions:  (array)$cached['permissions'],
            avatar:       (string)($user['avatar'] ?? ''),
            mustChangePassword: (int)($user['must_change_password'] ?? 0) === 1,
            // 老缓存条目没有这个键：按「可写」处理，Role 模型写入会 bump 版本号
            readOnly: (bool)($cached['readOnly'] ?? false),
        );
    }

    /**
     * 缓存未命中时的回源（带互斥，防击穿）。
     *
     * 所有用户的缓存共用**同一个版本号**，一次 `bump()`（改角色/菜单/授权）会让全站缓存同时失效，
     * 下一秒的并发请求会各自跑 3~4 条 SQL —— 这正是击穿的高发时刻。这里让：
     *   1. 抢到锁的请求回源 + 写缓存；
     *   2. 没抢到的请求短暂等待（最多 ~90ms）后直接读缓存；
     *   3. Redis 不可用（`enabled() = false`）时**不等待**，立即回源 —— 否则每个请求都白等 90ms。
     *
     * 拿不到锁且等不到结果时仍然自己回源：宁可多查一次库，也不能因为抢不到锁把用户判成未登录。
     *
     * @param array<string,mixed> $user 已查出的用户行
     * @return array{roleIds:array<int,int>,roles:array<int,string>,permissions:array<int,string>,superAdmin:bool,readOnly:bool}
     */
    private static function loadOrRebuild(int $userId, array $user): array
    {
        $token = PermissionCache::acquireBuildLock($userId);
        if ($token !== null) {
            try {
                // double-check：等锁期间可能已有别的请求写好
                $cached = PermissionCache::load($userId);
                if ($cached !== null) {
                    return $cached;
                }

                $cached = self::computeContext($userId, $user);
                PermissionCache::store($userId, $cached);

                return $cached;
            } finally {
                PermissionCache::releaseBuildLock($userId, $token);
            }
        }

        if (PermissionCache::enabled()) {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                usleep(30000);
                $cached = PermissionCache::load($userId);
                if ($cached !== null) {
                    return $cached;
                }
            }
        }

        $cached = self::computeContext($userId, $user);
        PermissionCache::store($userId, $cached);

        return $cached;
    }

    /**
     * 真正算一遍角色与权限（只在缓存未命中时调用）。
     *
     * @param  array<string,mixed> $user
     * @return array{roleIds:array<int,int>,roles:array<int,string>,permissions:array<int,string>,superAdmin:bool,readOnly:bool}
     */
    private static function computeContext(int $userId, array $user): array
    {
        $roleIds = self::effectiveRoleIds($userId, false);

        return [
            'roleIds'     => $roleIds,
            'roles'       => self::roleCodes($roleIds),
            'permissions' => self::permissions($roleIds),
            'superAdmin'  => self::hasSuperAdmin($roleIds),
            'readOnly'    => self::isReadOnlySet($roleIds),
        ];
    }

    /**
     * 只读角色判定：**所有**有效角色都是只读（且至少有一个有效角色）。
     *
     * 为什么是「全部」而不是「任一」：角色权限是并集语义 —— 用户身上只要挂了一个
     * 可写角色，他就确实拥有那些写节点，再按只读拦下来会与 RBAC 自相矛盾。
     * 反过来说，管理员不必给观察员配任何一个写角色，就能拿到一个稳定的只读身份。
     *
     * 超管角色永远不算只读：否则有人在 seed 里给 super_admin 勾上只读标记，
     * 全站就再也无法写任何东西（CheckAuth 对超管直通，但语义上也不该被标记）。
     *
     * @param array<int,int> $roleIds
     */
    private static function isReadOnlySet(array $roleIds): bool
    {
        if ($roleIds === []) {
            // 没有角色本来就没有权限节点，不需要额外闸门；
            // 也避免「新注册用户还没分配角色」被当成只读而出现奇怪的报错文案
            return false;
        }

        $rows = SoftDelete::apply(Db::name('role'))
            ->where('id', 'in', $roleIds)
            ->field(['id', 'code', 'is_readonly'])
            ->select()
            ->toArray();
        if ($rows === []) {
            return false;
        }

        foreach ($rows as $row) {
            if ((string)($row['code'] ?? '') === 'super_admin' || (int)($row['is_readonly'] ?? 0) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * 有效角色 = 直连角色 + 其所有祖先角色（子继承父，深度上限 5，防环）。
     *
     * 优先读 `PermissionCache`（`DataScope` 也会调用），命中可省一次查库；
     * `$useCache = false` 用于「正在构建缓存」的路径，避免自我递归。
     *
     * @return list<int>
     */
    public static function effectiveRoleIds(int $userId, bool $useCache = true): array
    {
        if ($useCache) {
            $cached = PermissionCache::load($userId);
            if ($cached !== null && isset($cached['roleIds'])) {
                return array_map('intval', (array)$cached['roleIds']);
            }
        }

        $direct = array_map('intval', Db::name('user_role')->where('user_id', $userId)->column('role_id'));
        if (!$direct) {
            return [];
        }

        // 已进回收站的角色不参与继承解析。
        $roleParent = SoftDelete::apply(Db::name('role'))->column('parent_id', 'id'); // id => parent_id

        $result = $direct;
        foreach ($direct as $roleId) {
            $current = $roleId;
            $guard = 0;
            while ($guard++ < 5 && isset($roleParent[$current]) && (int)$roleParent[$current] > 0) {
                $parent = (int)$roleParent[$current];
                if (in_array($parent, $result, true)) {
                    break; // 防环
                }
                $result[] = $parent;
                $current = $parent;
            }
        }

        return array_values(array_unique($result));
    }

    /** @param array<int, int> $roleIds */
    public static function hasSuperAdmin(array $roleIds): bool
    {
        if (!$roleIds) {
            return false;
        }
        // 软删的角色不能继续授予超管
        return SoftDelete::apply(Db::name('role'))->where('id', 'in', $roleIds)->where('code', 'super_admin')->count() > 0;
    }

    /**
     * @param array<int, int> $roleIds
     *
     * @return array<int,string>
     */
    public static function roleCodes(array $roleIds): array
    {
        if (!$roleIds) {
            return [];
        }
        return array_values(SoftDelete::apply(Db::name('role'))->where('id', 'in', $roleIds)->column('code'));
    }

    /**
     * 有效权限节点（所有有效角色的 role_node 并集）。
     *
     * @param array<int, int> $roleIds
     * @return list<string>
     */
    public static function permissions(array $roleIds): array
    {
        if (!$roleIds) {
            return [];
        }

        $nodes = array_values(array_unique(Db::name('role_node')->where('role_id', 'in', $roleIds)->column('node')));
        if (!$nodes) {
            return [];
        }

        // 菜单被删除（回收站）后其节点不再授权——否则「删了菜单」只是看不见入口，接口仍可调用。
        // 授权行刻意保留在 role_node 里，恢复菜单后即自动重新生效。
        $trashed = SoftDelete::onlyTrashed(Db::name('menu'))->column('node');
        if ($trashed) {
            $trashed = array_flip(array_map('strval', $trashed));
            $nodes   = array_values(array_filter($nodes, static fn ($node) => !isset($trashed[(string)$node])));
        }

        return $nodes;
    }
}
