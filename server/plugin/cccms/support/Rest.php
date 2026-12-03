<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Webman\Http\Request;

/**
 * REST 语义的取参工具。
 *
 * ## 为什么要有这一层
 *
 * 改造前所有写接口都是 `POST /user/update` + 请求体里的 `id`：HTTP 方法只表达
 * "这是个写操作"，资源标识藏在 body 里。网关 / 审计 / 缓存无法据此做任何判断，
 * 下游对接方也会把「动词进 URL」当成标准照抄。
 *
 * 改成 `PUT /user/{id}` 后，`id` 出现在**路径**里，于是出现一个新的取参口径问题：
 * 同一份控制器方法既要服务 REST 路径，又要兼容旧路径（请求体 / 查询串带 id）。
 * 这里用「路径优先、body 兜底」统一掉，避免每个控制器各写一遍 `?? 0`。
 *
 * ## 路径参数从哪来
 *
 * Webman 把命中的路由对象挂在 `$request->route` 上，占位符的值在
 * `$request->route->param('id')`。未命中路由（fallback / CLI）时 `$request->route`
 * 为 null，因此全部取参都必须容错。
 */
final class Rest
{
    /**
     * 取行标识：路径参数优先，其次请求体，最后查询串。
     *
     * @param string $name 占位符名（`/user/{id}` → `id`）
     */
    public static function id(Request $request, string $name = 'id'): int
    {
        $raw = self::pathParam($request, $name);

        if ($raw === null) {
            /** @var array<string, mixed> $post */
            $post = (array)$request->post();
            $raw = $post[$name] ?? $request->input($name);
        }

        if (!is_scalar($raw) || (string)$raw === '') {
            throw new ApiException(I18n::t('common.param_invalid', ['field' => $name]), ErrorCode::PARAM_INVALID);
        }

        $id = (int)$raw;
        if ($id <= 0) {
            throw new ApiException(I18n::t('common.param_invalid', ['field' => $name]), ErrorCode::PARAM_INVALID);
        }

        return $id;
    }

    /**
     * 只读路径参数；没有该占位符返回 null（区分"没传"与"传了空"）。
     */
    public static function pathParam(Request $request, string $name): ?string
    {
        $route = $request->route;
        if ($route === null) {
            return null;
        }

        $value = $route->param($name);
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $text = trim((string)$value);

        return $text === '' ? null : $text;
    }

    /** 路径里是否带某个占位符（用于"同一方法服务两种入口"时判断当前形态） */
    public static function hasPathParam(Request $request, string $name): bool
    {
        return self::pathParam($request, $name) !== null;
    }
}
