<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 会话令牌的浏览器通路：HttpOnly Cookie + CSRF 双提交。
 *
 * ## 为什么令牌必须离开 JS 可达的位置
 *
 * 令牌放在 JS 可读的存储里，任何一次 XSS（哪怕发生在第三方脚本）都能把它整个拿走：
 * 短 TTL 只是缩短窗口，攻击者拿到后的几小时内依然是合法会话。放进 HttpOnly Cookie 后
 * JS 永远读不到会话令牌，XSS 只能以「受害者身份发请求」，无法**带走**凭证离线重放。
 *
 * ## CSRF：双提交校验
 *
 * Cookie 会被浏览器自动附带，等于把「伪造请求」的门槛从"拿凭证"降到"诱导点击"，
 * 所以必须配 CSRF 防护。采用双提交模式：
 *   - 服务端下发 `cccms_csrf` Cookie（**不** HttpOnly，前端要读）；
 *   - 前端写请求把它复制进 `X-CSRF-Token` 请求头；
 *   - 服务端对「Cookie 通路的写请求」要求二者一致（`hash_equals`）。
 * 攻击者站点能诱导浏览器带 Cookie，但读不到 Cookie 值，也就凑不齐双提交。
 *
 * ## 两条通路
 *
 *   - **浏览器**：HttpOnly Cookie（本类）+ CSRF 头；
 *   - **非浏览器**（脚本 / 服务间调用）：`Authorization: Bearer` 请求头，不做 CSRF
 *     （没有浏览器自动附带的 Cookie，就没有 CSRF 问题）。
 *
 * Cookie 属性：`HttpOnly` + `SameSite=Lax` + HTTPS 下自动 `Secure`。
 * Lax 而不是 Strict：外部链接跳进后台时顶层 GET 能带上会话，用户不用重新登录；
 * CSRF 风险由写请求的显式校验兜住，与 SameSite 无关。
 */
final class CookieAuth
{
    /** 会话令牌 Cookie（HttpOnly，JS 不可读） */
    public const TOKEN_COOKIE = 'cccms_token';

    /** CSRF 双提交 Cookie（前端可读，写请求复制进 CSRF_HEADER） */
    public const CSRF_COOKIE = 'cccms_csrf';

    /** CSRF 双提交请求头 */
    public const CSRF_HEADER = 'X-CSRF-Token';

    /** CSRF Cookie 独立于会话 TTL：登出 / 过期由登出接口与令牌校验兜住 */
    private const CSRF_TTL = 604800;

    /** 需要 CSRF 校验的写方法 */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * 登录 / 重签（切换租户）：下发令牌 Cookie 并**轮换** CSRF Cookie。
     *
     * 只在显式重签的时机轮换：续期（reissue）若也轮换，并发请求会拿着旧 CSRF
     * 值打到已经轮换过的服务端，随机性 403 极难排查。
     */
    public static function issue(Response $response, Request $request, string $token, int $expiresAt): Response
    {
        return self::attach($response, $request, $token, $expiresAt, true);
    }

    /**
     * 滑动续期：只更新令牌 Cookie，CSRF Cookie 保持不变（并发安全，见 issue()）。
     */
    public static function reissue(Response $response, Request $request, string $token, int $expiresAt): Response
    {
        return self::attach($response, $request, $token, $expiresAt, false);
    }

    /** 登出：两个 Cookie 一并作废（Max-Age 为负立即过期） */
    public static function expire(Response $response, Request $request): Response
    {
        $secure = self::isSecure($request);

        return $response
            ->cookie(self::TOKEN_COOKIE, '', -1, '/', '', $secure, true, 'Lax')
            ->cookie(self::CSRF_COOKIE, '', -1, '/', '', $secure, false, 'Lax');
    }

    /**
     * CSRF 双提交校验：Cookie 通路（无 Authorization 头）的写请求必须头值 = Cookie 值。
     *
     * 令牌在 Authorization 头里时跳过：该通路没有浏览器自动附带 Cookie，不存在 CSRF 面。
     */
    public static function verifyWrite(Request $request): bool
    {
        if (self::hasBearer($request) || !in_array($request->method(), self::WRITE_METHODS, true)) {
            return true;
        }

        $cookie = (string)$request->cookie(self::CSRF_COOKIE, '');
        $header = (string)$request->header(self::CSRF_HEADER, '');

        return $cookie !== '' && $header !== '' && hash_equals($cookie, $header);
    }

    /** 本次请求是否带了 Authorization 头（区分浏览器 / 非浏览器通路） */
    public static function hasBearer(Request $request): bool
    {
        return preg_match('/^Bearer\s+\S+$/i', trim((string)$request->header('Authorization', ''))) === 1;
    }

    /**
     * HTTPS 判定：反代场景看 `X-Forwarded-Proto`；也可用 `AUTH_COOKIE_SECURE`
     * 强制开启（出口前面有 TLS 卸载、头可能丢失的部署）。
     */
    public static function isSecure(Request $request): bool
    {
        if ((bool)config('plugin.cccms.auth.cookie_secure', false)) {
            return true;
        }

        return strtolower((string)$request->header('X-Forwarded-Proto', '')) === 'https';
    }

    private static function attach(
        Response $response,
        Request $request,
        string $token,
        int $expiresAt,
        bool $rotateCsrf
    ): Response {
        $lifetime = max(1, $expiresAt - time());
        $secure   = self::isSecure($request);

        $response = $response->cookie(self::TOKEN_COOKIE, $token, $lifetime, '/', '', $secure, true, 'Lax');

        $existing = (string)$request->cookie(self::CSRF_COOKIE, '');
        if ($rotateCsrf || $existing === '') {
            $response = $response->cookie(
                self::CSRF_COOKIE,
                bin2hex(random_bytes(32)),
                self::CSRF_TTL,
                '/',
                '',
                $secure,
                false,
                'Lax'
            );
        }

        return $response;
    }
}
