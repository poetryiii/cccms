<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\ClientIp;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use plugin\cccms\support\RateLimiter;
use plugin\cccms\support\Result;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 接口限流：按「用户 + 路由」计数，超限返回 429 + `Retry-After`。
 *
 * 位置在 `CheckLogin` **之后**：登录用户按「用户 + 路由」计数；
 * 未登录的 `#[NoLogin]` 路由按「IP + 路径」用更宽松的阈值兜底
 * （登录失败锁定另由 `LoginThrottle` 负责，两者互不替代）。
 *
 * 命中 `security.rate_limit_whitelist`（一行一条的路径前缀）直接放行、不计入限流 ——
 * 给业务同步这类高频合法接口留个口子，其余接口照常限流。
 *
 * 超限时**直接返回响应**而不抛异常：`ApiException` 走 `ExceptionHandler` 渲染，
 * 拿不到地方挂 `Retry-After` 响应头；这里复用 `Result::fail()` 保证响应体结构与
 * 其它失败完全一致（Cors 在外层，`X-Trace-Id` 等响应头仍会补上）。
 */
class RateLimit implements MiddlewareInterface
{
    /** 不参与匿名限流的探活 / 指标路径 */
    private const PROBES = ['/ping', '/healthz', '/metrics'];

    public function process(Request $request, callable $handler): Response
    {
        $user = $request->user;
        $path = '/' . ltrim($request->path(), '/');

        // 探活 / 指标是监控系统按秒打的，匿名 IP 维度限流不该把它们算进去
        if (in_array($path, self::PROBES, true)) {
            return $handler($request);
        }

        // 白名单（如业务同步）：命中直接放行、不计入限流，见 RateLimiter::isWhitelisted
        if (RateLimiter::isWhitelisted($path)) {
            return $handler($request);
        }

        // 未登录（含 #[NoLogin] 路由）按「IP + 路径」做**宽松**限流。
        // 早先这里直接放行，等于所有匿名接口（验证码 / 找回密码 / 埋点上报）
        // 都没有任何速率上限，只靠各自业务节流；脚本可无限刷验证码与短信通道。
        if ($user === null) {
            $ip      = ClientIp::resolve($request);
            $verdict = RateLimiter::hit('anon:' . $ip . ':' . $path, false, RateLimiter::anonymousLimit());

            return $verdict['allowed'] ? $handler($request) : self::rejected($verdict['retry_after'], $verdict['limit']);
        }

        $verdict = RateLimiter::hit($user->id . ':' . $path, RateLimiter::isHeavy($path));

        return $verdict['allowed']
            ? $handler($request)
            : self::rejected($verdict['retry_after'], $verdict['limit']);
    }

    /** 429 响应：结构与其它失败一致，并带齐 Retry-After / X-RateLimit-* 头 */
    private static function rejected(int $retryAfter, int $limit): Response
    {
        return Result::fail(
            I18n::t('common.too_many_requests', ['seconds' => $retryAfter]),
            ErrorCode::RATE_LIMITED
        )->withHeaders([
            'Retry-After'           => (string)$retryAfter,
            'X-RateLimit-Limit'     => (string)$limit,
            'X-RateLimit-Remaining' => '0',
        ]);
    }
}
