<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 只读角色的最终执行闸。
 *
 * ## 语义
 *
 * `is_readonly` 与权限节点是**正交**的两层：
 *   - `sys_role_node` 决定「能对哪些资源执行哪些动作」；
 *   - `is_readonly` 决定「一律不写」，即使管理员手滑给这个角色勾了写按钮也拦得住。
 *
 * 造一个「客户方观察员」原先要在 200+ 个节点里逐条排除写按钮，漏一个就破功；
 * 现在只要勾一个开关，节点照常按「只读需要看什么」来配。
 *
 * ## 拦什么
 *
 * 只拦**需要权限节点**的写请求（`#[Permission]` 且非 GET/HEAD/OPTIONS）：
 *   - `#[NoAuth]` 是「登录即可」的自助操作（退出、改密、我的消息、附件下载、导出自己的任务），
 *     只读用户当然也需要，绝不拦；
 *   - `#[NoLogin]` 与超管直通；
 *   - `#[Permission(readLike: true)]` 用于「POST 但语义是读」的端点（预览、导出模板）。
 *
 * ## 判定用户是否只读
 *
 * 由 `AuthService::computeContext()` 算好放进 `UserContext::$readOnly`（走 RBAC 缓存，
 * 不在每请求里再查一次角色表）。只有**所有**有效角色都是只读时才生效 —— 角色权限是并集，
 * 用户身上挂了任意一个可写角色就确实拥有那些写节点。
 */
final class ReadOnlyGate
{
    /** 不会产生副作用的 HTTP 方法 */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * @param array<string,mixed> $meta `PermissionMeta::of()` 的结果
     */
    public static function assertWritable(UserContext $user, array $meta, string $method): void
    {
        if (!$user->readOnly || $user->isSuperAdmin()) {
            return;
        }

        if (!self::isWrite($method, $meta)) {
            return;
        }

        throw new ApiException(I18n::t('common.readonly_forbidden'), ErrorCode::NO_PERMISSION);
    }

    /**
     * 这个「HTTP 方法 + 权限注解」是否产生副作用（写）。
     *
     * 与 `assertWritable()` **同一口径**：GET / HEAD / OPTIONS 与显式 `readLike` 的
     * POST（预览、导出模板）都算读。之所以抽成公开方法，是为了让「能力清单 / 接口文档」
     * 里的读写字样由运行时闸门自己给出 —— 文档标成读、运行时却按写拦下，比不标更误导人。
     *
     * @param array<string,mixed> $meta `PermissionMeta::of()` 的结果
     */
    public static function isWrite(string $method, array $meta): bool
    {
        if (in_array(strtoupper($method), self::SAFE_METHODS, true)) {
            return false;
        }

        return empty($meta['readLike']);
    }
}
