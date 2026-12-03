<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\FilterInput;
use plugin\cccms\support\I18n;
use plugin\cccms\support\PermissionMeta;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 请求形状约束：方法白名单（405）→ 可写字段裁剪 → 编码白名单（406）。
 *
 * 可写字段裁剪放在这里而不是各 Logic 里：`#[Restrict(methods:..., fields:...)]` 是**声明**，
 * 声明就该由框架执行。Logic 里的 `FilterInput::only()` 仍是第二道防线（命令可静态校验），
 * 但漏写它不再等于 Mass Assignment 成立。
 */
class ResponseEncode implements MiddlewareInterface
{
    /** 视为"写请求"的方法：只有它们需要字段白名单 */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function process(Request $request, callable $handler): Response
    {
        $controller = $request->controller;
        if (!is_string($controller) || $controller === '') {
            return $handler($request);
        }

        $meta = PermissionMeta::of($controller, (string)$request->action);

        // 方法白名单
        if ($meta['methods'] !== [] && !in_array($request->method(), $meta['methods'], true)) {
            throw new ApiException(I18n::t('common.method_not_allowed', ['method' => $request->method()]), ErrorCode::METHOD_NOT_ALLOWED);
        }

        // 可写字段白名单：声明了就按声明裁剪，白名单外的键一律丢弃
        if ($meta['fields'] !== null && in_array($request->method(), self::WRITE_METHODS, true)) {
            $request->setPost(self::pick((array)$request->post(), (array)$meta['fields']));
        }

        // 编码白名单
        $allow = $meta['encode'] ?? (array)config('plugin.cccms.response.default', ['json']);
        $want  = (string)$request->input('format', $allow[0] ?? 'json');
        if (!in_array($want, $allow, true)) {
            throw new ApiException(I18n::t('common.encoding_not_acceptable', ['encoding' => $want]), ErrorCode::NOT_ACCEPTABLE);
        }
        $request->encode = $want;

        return $handler($request);
    }

    /**
     * 按白名单裁剪请求体，支持 `前缀.*` 形式的前缀放行。
     *
     * 为什么需要通配：配置页的可写键集合由数据库（`sys_config`）决定 —— 插件新增
     * 配置项时不该回来改一次注解常量（那正是「页面看得见、保存存不进去」的来源）。
     * 通配只对显式声明的 `.*` 生效，`plugin.*` 也只放行插件配置命名空间；
     * 系统级键仍逐个列在 `ConfigController::WRITABLE` 里。
     *
     * 放行的只是「形状」，不是「权限」：真正能写哪些行仍由 `ConfigLogic::save()`
     * 按「DB 里已存在」兜底，高风险项再由 `sys_config.admin_only` 拦一道。
     *
     * @param array<string,mixed> $post
     * @param string[]            $fields
     * @return array<string,mixed>
     */
    private static function pick(array $post, array $fields): array
    {
        $exact    = [];
        $prefixes = [];
        foreach ($fields as $field) {
            $field = (string)$field;
            if (str_ends_with($field, '.*')) {
                $prefixes[] = substr($field, 0, -1);
            } else {
                $exact[] = $field;
            }
        }

        $out = FilterInput::only($post, $exact);
        if ($prefixes === []) {
            return $out;
        }

        foreach ($post as $key => $value) {
            $key = (string)$key;
            foreach ($prefixes as $prefix) {
                if ($prefix !== '' && str_starts_with($key, $prefix)) {
                    $out[$key] = $value;
                    break;
                }
            }
        }

        return $out;
    }
}
