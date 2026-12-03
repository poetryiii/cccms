<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\model\RoleResource;
use plugin\cccms\support\AuthService;

/**
 * 角色 → 业务资源白名单的**唯一解析入口**。
 *
 * ## 补的是哪一维
 *
 * - `sys_role_node`（功能权限）：能不能点业务菜单；
 * - `sys_role.data_scope`（数据档位）：按「本人 / 本部门 / 全部」看多宽；
 * - **本表**：这个角色具体能用哪几个业务对象（业务对象 …）。
 *
 * 「资源类型」不由本类定义：每种类型属于某个业务插件，由插件在自己的
 * `db/role_resource.php` 里登记，见 {@see RoleResourceRegistry}。本类只负责
 * 「按类型取白名单 / 取交集 / 管理端读写」，不掺任何业务名词。
 *
 * 前两维都无法表达「某角色只能看这 5 个对象」「另一角色只看本公司的数据」，
 * 而业务插件原本把隔离键放在请求参数里。
 *
 * ## 语义（重要）
 *
 * `idsFor()` 返回：
 *   - `null` = **未配置授权，不收窄**（向后兼容：老部署 / 单企业场景一行不改也能跑）；
 *   - `[]`  = 明确一个都不允许；
 *   - 非空 = 只放行这些 ID，**调用方必须把它落到 SQL 条件里**。
 *
 * 只要用户任一有效角色（直连 + 祖先）配了该类型的授权，就按这些授权的**并集**收窄；
 * 其余没配授权的角色不会把范围"放大"回来。超管与无身份（CLI / 免登录）返回 null。
 *
 * 注意这是「按角色收窄」，不是独立的授权系统：功能节点与数据档位仍然照常生效，
 * 三条链路取交集，任何一条挡住都挡住。
 */
final class RoleResourceGrant
{
    /**
     * 解析当前用户可见的业务资源 ID。
     *
     * @return list<string>|null null = 不收窄
     */
    public static function idsFor(?UserContext $user, string $type): ?array
    {
        self::assertType($type);

        if ($user === null || $user->isSuperAdmin()) {
            return null;
        }

        $roleIds = AuthService::effectiveRoleIds($user->id, true);
        if ($roleIds === []) {
            return null;
        }

        $ids = RoleResource::withoutGlobalScope()
            ->whereIn('role_id', $roleIds)
            ->where('resource_type', $type)
            ->column('resource_id');

        if ($ids === []) {
            return null;
        }

        return array_values(array_unique(array_map('strval', $ids)));
    }

    /**
     * 把「请求里指定的资源 ID」与授权集合取交集；越权直接抛 403。
     *
     * 与直接在查询里 `whereIn` 相比，显式抛错更好排查：
     * 「配了授权但传了别人的 ID」不该静默返回空列表让人以为「今天没数据」。
     *
     * @param  list<string>|null $allowed
     * @return list<string>|null null = 不收窄；否则为最终可用的 ID 列表
     */
    public static function intersect(?array $allowed, string $requested, string $label = '资源'): ?array
    {
        if ($allowed === null) {
            return null;
        }

        $requested = trim($requested);
        if ($requested === '') {
            return $allowed;
        }

        if (!in_array($requested, $allowed, true)) {
            throw new ApiException(
                I18n::t('role.resource_forbidden', ['label' => $label]),
                ErrorCode::NO_PERMISSION
            );
        }

        return [$requested];
    }

    /**
     * 列出某角色在某类型下的全部授权（管理端用）。
     *
     * @return list<string>
     */
    public static function listForRole(int $roleId, string $type): array
    {
        self::assertType($type);

        return array_values(array_map('strval', RoleResource::withoutGlobalScope()
            ->where('role_id', $roleId)
            ->where('resource_type', $type)
            ->column('resource_id')));
    }

    /**
     * 整体替换某角色在某类型下的授权（管理端用）。同事务内完成，不留半截状态。
     *
     * @param list<string> $ids
     */
    public static function replaceForRole(int $roleId, string $type, array $ids): void
    {
        self::assertType($type);

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => trim((string)$id), $ids),
            static fn (string $id): bool => $id !== ''
        )));

        \think\facade\Db::transaction(static function () use ($roleId, $type, $ids): void {
            RoleResource::withoutGlobalScope()
                ->where('role_id', $roleId)
                ->where('resource_type', $type)
                ->delete();

            $now = date('Y-m-d H:i:s');
            foreach ($ids as $id) {
                RoleResource::withoutGlobalScope()->insert([
                    'role_id'       => $roleId,
                    'resource_type' => $type,
                    'resource_id'   => mb_substr($id, 0, 64),
                    'create_time'   => $now,
                ]);
            }

            // 授权变更不改动角色/节点，权限缓存里的 permissions 仍然有效；
            // 但业务侧若缓存过资源集合，这里给出一个统一的失效点。
            PermissionCache::bump();
        });
    }

    /**
     * 前端下拉用的类型字典（来自各插件登记的 `db/role_resource.php`）。
     *
     * @return list<array{value:string,label:string,remote:bool}>
     */
    public static function types(): array
    {
        return RoleResourceRegistry::types();
    }

    public static function assertType(string $type): void
    {
        // 未登记即拒绝：否则能写进一堆「没有任何代码读」的授权行，看着有权限其实全开
        if (!RoleResourceRegistry::has($type)) {
            throw new ApiException(
                I18n::t('role.resource_type_invalid', ['type' => $type]),
                ErrorCode::PARAM_INVALID
            );
        }
    }
}
