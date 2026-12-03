<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use InvalidArgumentException;
use Throwable;
use support\Log;

/**
 * 数据权限：规则读取与组织树展开（角色 / 岗位 / 本部门及下级）。
 *
 * 子树展开带环保护：部门表被误改出环时不能把查询拖死，
 * 所以这里用带 visited 的迭代而不是递归拼接 IN 列表。
 *
 * 由 `DataScope` 组合。
 */
trait DataScopeLookupTrait
{
    /**
     * 规则损坏时记一条日志（每请求最多一条，避免列表循环里刷屏）。
     *
     * 常驻进程下不能用静态变量节流（会跨请求泄漏），所以标记挂在 request 上；
     * CLI 没有 request 时直接写 —— 那里的数据量本来就不大。
     */
    private static function reportBrokenRule(InvalidArgumentException $e): void
    {
        $request = function_exists('request') ? request() : null;
        if ($request !== null) {
            if (!empty($request->dataScopeRuleBrokenLogged)) {
                return;
            }
            $request->dataScopeRuleBrokenLogged = true;
        }

        try {
            Log::channel('scope')->warning('数据权限规则损坏，已按 fail-closed 返回空集：' . $e->getMessage());
        } catch (Throwable) {
            // 日志失败不能影响业务（本来就是因为规则坏了才有这条日志）
        }
    }

    /**
     * 读取适用的数据权限规则（从 scope plan 取，不再查库）。
     *
     * @param string|null $action 'row' 或 'field'（null=全部）
     * @param string      $table  当前查询的表（不含前缀）
     * @return array<int,array<string,mixed>>
     */
    private static function rules(UserContext $user, ?string $action, string $table = ''): array
    {
        $plan = self::plan($user);

        // 动作过滤（原先是 SQL where，现在数据已在内存）
        $all = $plan['rules'];
        if ($action === 'row') {
            $all = array_filter($all, static fn ($r): bool => (string)($r['action'] ?? '') === 'row');
        } elseif ($action === 'field') {
            $all = array_filter($all, static fn ($r): bool => (string)($r['action'] ?? '') !== 'row');
        }
        $all = array_values($all);

        // 目标表过滤：规则没指定表 = 对所有模块生效；指定了表的，只在该表上生效。
        // 调用方没声明自己的表时，指定了表的规则一律不用（避免把别的表的列拼进当前 SQL）。
        // 未接入数据权限的表即使被写了规则也不会生效（与「受控表」保持一致）。
        $guarded = $plan['tables'];
        $all     = array_values(array_filter(
            $all,
            static function ($r) use ($table, $guarded) {
                $bound = (string)($r['table_name'] ?? '');
                if ($bound === '') {
                    return true;
                }
                return $table !== '' && $bound === $table && in_array($bound, $guarded, true);
            }
        ));

        $postIds     = $plan['postIds'];
        // 角色绑定按「有效角色（直连 + 祖先）」判定，与鉴权口径一致
        $roleIds     = $plan['effectiveRoleIds'];
        $deptIds     = $plan['deptIds'];

        return array_values(array_filter(
            $all,
            function ($r) use ($user, $postIds, $roleIds, $deptIds) {
                $dept = json_decode((string)($r['dept_ids'] ?? 'null'), true);
                $dept = is_array($dept) ? array_map('intval', $dept) : [];

                // 逐维度判定，只收集**已填写**的维度：未填写 = 不限，不参与判断。
                // 若把未填写也算作「不命中」，只绑一项的 and 规则将永不生效。
                $hits = [];
                if ((int)$r['user_id'] > 0) {
                    $hits[] = (int)$r['user_id'] === $user->id;
                }
                if ((int)$r['post_id'] > 0) {
                    $hits[] = in_array((int)$r['post_id'], $postIds, true);
                }
                if ((int)$r['role_id'] > 0) {
                    $hits[] = in_array((int)$r['role_id'], $roleIds, true);
                }
                if ($dept !== []) {
                    // 绑定部门展开成子树后再与「用户所属部门」求交集
                    $hits[] = count(array_intersect(self::deptAndChildren($dept, $user), $deptIds)) > 0;
                }

                if ($hits === []) {
                    return true; // 无绑定 = 全局规则
                }

                // and：所有已填写的维度都命中；or：命中任一即可。
                // 列是 NOT NULL DEFAULT 'or'，非法值只可能来自手改 SQL，一律按 or 处理。
                $mode = strtolower(trim((string)$r['bind_mode']));
                if (!in_array($mode, self::BIND_MODES, true)) {
                    $mode = 'or';
                }

                return $mode === 'and' ? !in_array(false, $hits, true) : in_array(true, $hits, true);
            }
        ));
    }

    /**
     * 我的角色（取 plan，请求内只查一次）；用「有效角色（直连 + 祖先）」，与鉴权同口径
     *
     * @return array<int, int>
     */
    private static function userRoleIds(UserContext $user): array
    {
        return self::plan($user)['effectiveRoleIds'];
    }

    /**
     * 我的岗位（取 plan，请求内只查一次）
     *
     * @return array<int, int>
     */
    private static function userPostIds(UserContext $user): array
    {
        return self::plan($user)['postIds'];
    }

    /**
     * 我所属部门（取 plan，请求内只查一次）
     *
     * @return array<int, int>
     */
    private static function userDeptIds(UserContext $user): array
    {
        return self::plan($user)['deptIds'];
    }

    /**
     * 我所属部门及其所有下级（取 plan 的部门树，不再重复查库）
     *
     * @return array<int, int>
     */
    private static function userDeptSubtreeIds(UserContext $user): array
    {
        return self::deptAndChildren(self::plan($user)['deptIds'], $user);
    }

    /**
     * 我所属部门（不含下级）。
     *
     * 供模型声明自定义 owner / dept 落地方式时复用（如部门表：「仅本人」= 我所属的部门），
     * 与行级规则的动态变量 `{dept.ids}` 取值一致。
     *
     * @return array<int,int>
     */
    public static function myDeptIds(UserContext $user): array
    {
        return self::userDeptIds($user);
    }

    /**
     * 我所属部门及其所有下级，与动态变量 `{dept.subtree}` 取值一致。
     *
     * @return array<int,int>
     */
    public static function myDeptSubtreeIds(UserContext $user): array
    {
        return self::userDeptSubtreeIds($user);
    }

    /**
     * 部门子树展开：给定部门 + 其所有下级部门。
     *
     * 走 `path` 前缀匹配（见 `DataScope::deptSubtreeIds()`），并按用户实例做请求级缓存：
     * 同一次请求里的多条规则、多次模型查询共用一份结果。
     *
     * @param array<int,int> $ids
     * @return array<int, int>
     */
    private static function deptAndChildren(array $ids, ?UserContext $user = null): array
    {
        $user ??= self::currentUser();

        return $user === null ? DeptPath::subtreeIds($ids) : self::deptSubtreeIds($user, $ids);
    }
}
