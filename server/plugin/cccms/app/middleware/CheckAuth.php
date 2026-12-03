<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PermissionMeta;
use plugin\cccms\support\PlatformNodes;
use plugin\cccms\support\ReadOnlyGate;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 授权：fail-closed 校验 slug。
 *
 * 唯一允许「无控制器」通过的场景是闭包路由，且必须在 `CLOSURE_ALLOW` 里逐条登记：
 * 闭包路由没有反射目标，`PermissionMeta` 读不到 `#[Permission]`，`perm-scan` 也扫不到它 ——
 * 默认放行等于给下游留一条"新增一个闭包路由就静默失去鉴权"的暗道。
 */
class CheckAuth implements MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response
    {
        $controller = $request->controller;
        if (!is_string($controller) || $controller === '') {
            // 没有匹配到任何路由（`disableDefaultRoute` 下的 404）：交给后续处理，
            // 这里拦下来只会把 404 变成 500
            if ($request->route === null) {
                return $handler($request);
            }

            $path = '/' . ltrim($request->path(), '/');
            // 允许以闭包形式注册、且自行保证鉴权的路径前缀（见 config/auth.php 的 closure_allow）。
            // 默认空：插件路由一律用 `[Controller::class, 'method']`。
            foreach ((array)config('plugin.cccms.auth.closure_allow', []) as $allowed) {
                if (is_string($allowed) && $allowed !== '' && str_starts_with($path, $allowed)) {
                    return $handler($request);
                }
            }

            // 路由存在但定位不到控制器（闭包路由）= 无法判定权限。拒绝，而不是放行。
            throw new ApiException(
                I18n::t('common.permission_not_declared', ['target' => $path]),
                ErrorCode::INTERNAL_ERROR
            );
        }

        $meta = PermissionMeta::of($controller, (string)$request->action);

        if ($meta['noLogin']) {
            return $handler($request);
        }

        $user = $request->user;
        if ($user === null) {
            throw new ApiException(I18n::t('common.unauthorized'), ErrorCode::UNAUTHORIZED);
        }

        // 平台级节点按「生效租户」硬拒，超管也不例外（切换租户后同样不能用）。
        // 放在超管直通之前：菜单隐藏与授权护栏都是配置层面的，这里才是最终执行闸。
        PlatformNodes::assertAccessible($user, $meta['slug']);

        if ($meta['noAuth'] || $user->isSuperAdmin()) {
            // NoAuth = 「登录即可」的自助操作（退出、改密、我的消息、附件下载…）。
            // 只读角色同样需要它们，否则连退出登录都做不到。
            return $handler($request);
        }

        // 只读角色：所有「需要权限节点」的写请求在这里统一拒绝。
        // 放在节点校验之前 —— 越早拦越好，也不必把「有没有这个节点」回给只读用户。
        ReadOnlyGate::assertWritable($user, $meta, (string)$request->method());

        if ($meta['slug'] === null) {
            // fail-closed：接口未声明权限，直接拒绝
            throw new ApiException(
                I18n::t('common.permission_not_declared', ['target' => "{$controller}::{$request->action}"]),
                ErrorCode::INTERNAL_ERROR
            );
        }

        if (!$user->hasPermission($meta['slug'])) {
            throw new ApiException(I18n::t('common.no_permission', ['slug' => $meta['slug']]), ErrorCode::NO_PERMISSION);
        }

        return $handler($request);
    }
}
