<?php

declare(strict_types=1);

use plugin\cccms\support\CookieAuth;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\TokenService;
use Webman\Http\Request;

/**
 * 只加载 `plugin/cccms/config/auth.php`（其余配置排除）：
 * 测试运行器没有 webman 运行时，include route.php / middleware.php 等会直接报错。
 */
$loadAuthConfig = static function (): void {
    Webman\Config::load(
        __DIR__ . '/../../plugin/cccms/config',
        ['app', 'bootstrap', 'cors', 'database', 'exception', 'filesystem', 'log', 'middleware', 'process', 'response', 'route', 'upgrade'],
        'plugin.cccms'
    );
};

/** 造一个最小请求：可带 Cookie 头、Authorization 头与请求体 */
$makeRequest = static function (array $headers = [], string $method = 'POST', string $path = '/user/save'): Request {
    $raw = "{$method} {$path} HTTP/1.1\r\nHost: localhost\r\n";
    foreach ($headers as $name => $value) {
        $raw .= "{$name}: {$value}\r\n";
    }

    return new Request($raw . "\r\n");
};

return static function () use ($loadAuthConfig, $makeRequest): void {
    $loadAuthConfig();

    suite('会话令牌的 Cookie 通路（Token 安全模式）');

    test('令牌 Cookie 是 HttpOnly + SameSite=Lax，JS 读不到', function () use ($makeRequest): void {
        $response = CookieAuth::issue(
            response('ok'),
            $makeRequest([], 'POST', '/auth/login'),
            'jwt-token',
            time() + 7200
        );

        $cookies = (array)$response->getHeader('Set-Cookie');
        $raw     = implode('; ', array_map('strval', $cookies));

        contains('cccms_token=jwt-token', $raw, '会话 Cookie 必须下发');
        contains('HttpOnly', $raw, '会话令牌必须 HttpOnly（XSS 才带不走凭证）');
        contains('SameSite=Lax', $raw);
        contains('cccms_csrf=', $raw, 'CSRF 双提交 Cookie 必须同时下发');
    });

    test('CSRF Cookie 不带 HttpOnly（前端要读来填请求头）', function () use ($makeRequest): void {
        $response = CookieAuth::issue(response('ok'), $makeRequest(), 'jwt', time() + 600);

        foreach ((array)$response->getHeader('Set-Cookie') as $cookie) {
            if (str_starts_with((string)$cookie, 'cccms_csrf=')) {
                ok(!str_contains((string)$cookie, 'HttpOnly'), 'CSRF Cookie 必须可被 JS 读取');

                return;
            }
        }

        fail('缺少 CSRF Cookie');
    });

    test('续期只更新令牌 Cookie，不轮换 CSRF（并发请求才不会被随机 403）', function () use ($makeRequest): void {
        $request = $makeRequest(['Cookie' => 'cccms_csrf=stable-value']);
        $response = CookieAuth::reissue(response('ok'), $request, 'jwt2', time() + 600);

        $raw = implode('; ', array_map('strval', (array)$response->getHeader('Set-Cookie')));

        contains('cccms_token=jwt2', $raw);
        ok(!str_contains($raw, 'cccms_csrf='), '续期不应重发 CSRF Cookie');
    });

    test('Cookie 通路的写请求必须过双提交校验', function () use ($makeRequest): void {
        $request = $makeRequest([
            'Cookie'        => 'cccms_token=jwt; cccms_csrf=abc',
            'X-CSRF-Token'  => 'abc',
        ]);
        ok(CookieAuth::verifyWrite($request), '头值 = Cookie 值时应放行');

        $mismatch = $makeRequest([
            'Cookie'       => 'cccms_token=jwt; cccms_csrf=abc',
            'X-CSRF-Token' => 'forged',
        ]);
        ok(!CookieAuth::verifyWrite($mismatch), '头值不一致必须拒绝');

        $missing = $makeRequest(['Cookie' => 'cccms_token=jwt; cccms_csrf=abc']);
        ok(!CookieAuth::verifyWrite($missing), '缺请求头必须拒绝');
    });

    test('读请求与 Bearer 通路不做 CSRF 校验（没有浏览器自动携带的 Cookie）', function () use ($makeRequest): void {
        ok(CookieAuth::verifyWrite($makeRequest([], 'GET', '/user')), 'GET 不改状态，无需 CSRF');
        ok(
            CookieAuth::verifyWrite($makeRequest(['Authorization' => 'Bearer jwt'], 'POST', '/user/save')),
            'Bearer 通路无 CSRF 面'
        );
    });

    test('令牌解析：Authorization 头优先，其次 HttpOnly Cookie', function () use ($makeRequest): void {
        $cookieOnly = $makeRequest(['Cookie' => 'cccms_token=cookie-jwt']);
        same('cookie-jwt', TokenService::fromRequest($cookieOnly));

        $both = $makeRequest(['Cookie' => 'cccms_token=cookie-jwt', 'Authorization' => 'Bearer header-jwt']);
        same('header-jwt', TokenService::fromRequest($both), '显式请求头优先');
        ok(CookieAuth::hasBearer($both));
        ok(!CookieAuth::hasBearer($cookieOnly));
    });

    test('登出把两个 Cookie 都置为已过期', function () use ($makeRequest): void {
        $response = CookieAuth::expire(response('ok'), $makeRequest([], 'POST', '/auth/logout'));

        $raw = implode('; ', array_map('strval', (array)$response->getHeader('Set-Cookie')));

        contains('cccms_token=', $raw);
        contains('Max-Age=-1', $raw, '负 Max-Age 才是立即删除');
        contains('cccms_csrf=', $raw);
    });

    test('CSRF 失败有专属错误码，且映射 403', function (): void {
        same(403, ErrorCode::http(ErrorCode::CSRF_INVALID));
        ok(ErrorCode::known(ErrorCode::CSRF_INVALID), '错误码必须登记（未登记会按 500 处理）');
    });
};
