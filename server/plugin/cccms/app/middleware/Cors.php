<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\Tracing\TraceContext;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 跨域处理 + 请求标识（trace / action / session）。
 *
 * 三个 ID 在这里落到 `$request` 上，后续中间件（OperationLog）与控制器直接读：
 *   - `traceId`：**一次 HTTP 请求**，W3C 32 位 16 进制。由最外层 `Tracing` 生成
 *     （可继承上游 `traceparent`），本中间件只做兜底生成并回写 `X-Trace-Id`；
 *   - `actionId`：**一次用户操作**（进页面 / 点保存），由前端生成并经 `X-Action-Id` 传入，
 *     一次操作的多个请求共用它，日志页的「链路视图」按它聚合；
 *   - `sessionId`：**一次页面会话**（刷新即换），由前端生成并经 `X-Session-Id` 传入，
 *     用于审计视角的「会话轨迹」。
 *
 * 为什么 action / session 由前端给：只有前端知道"一次操作"从哪开始 —— 后端若按请求生成，
 * 一个请求只有一条日志，"链路"永远只有一行；若按时间窗口猜，又会把连续操作并成一条。
 *
 * 传入值必须通过格式与长度校验（与日志表 32 字节一致），不合法一律丢弃：
 * 避免把任意文本写进日志 / 响应头。跨域下前端要发这两个自定义头，必须出现在
 * `Access-Control-Allow-Headers` 里。
 *
 * 跨域来源取 `plugin.cccms.cors.origin` 白名单（`.env` 的 `CORS_ORIGIN`，逗号分隔）：
 * 命中才回显具体 Origin，未命中**一个 CORS 头都不下发**，由浏览器自行拦截。
 * 默认白名单为空 = 只允许同源（见 `config/cors.php` 的说明）。
 */
class Cors implements MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response
    {
        // 链路 ID 由最外层的 Tracing 中间件生成（可继承上游 traceparent）。
        // 这里只兜底：单独使用 Cors（单测 / 裸链）时自己生成一个，
        // 保证任何入口进来的请求都有 ID，日志与 sys_log 永远能对上。
        $traceId = TraceContext::isValidTraceId((string)$request->traceId)
            ? (string)$request->traceId
            : TraceContext::newTraceId();
        $request->traceId = $traceId;
        $request->actionId = self::correlationId($request->header('X-Action-Id', ''));
        $request->sessionId = self::correlationId($request->header('X-Session-Id', ''));

        $origin = self::allowedOrigin($request);

        if ($request->method() === 'OPTIONS') {
            $response = response('', 204);
        } else {
            $response = $handler($request);
        }

        // 只有「带 Origin 且命中白名单」才下发 CORS 放行头：
        // 未命中时连 Allow-Methods / Allow-Headers 都不给，避免向未授权来源泄露接口形状；
        // 同源请求浏览器不做 CORS 校验，给了也没意义。
        $headers = ['X-Trace-Id' => $traceId];

        if ($origin !== '') {
            $headers += [
                'Access-Control-Allow-Origin'      => $origin,
                'Access-Control-Allow-Methods'     => 'GET, POST, PUT, DELETE, PATCH, OPTIONS',
                // X-CSRF-Token：会话令牌走 HttpOnly Cookie，写请求的双提交头必须放行
                // X-Client-Profile / X-Client-Build：设备画像指纹与前端版本号（自定义头，跨域需放行）
                // 刻意不放行 X-Trace-Id：链路 ID 只由服务端生成，允许客户端传入即可伪造审计链路
                'Access-Control-Allow-Headers'     => 'Authorization, Content-Type, X-Requested-With, X-Action-Id, X-Session-Id, X-CSRF-Token, X-Client-Profile, X-Client-Build, traceparent, tracestate',
                // 会话令牌经 Cookie 携带，跨域部署时必须允许携带凭证；
                // 来源是显式回显的白名单（绝不返回 *），与凭证模式不冲突
                'Access-Control-Allow-Credentials' => 'true',
                'Access-Control-Max-Age'           => '86400',
                // 跨域下响应头默认不可读：滑动续期的 X-Refresh-Token 必须在此声明，
                // 否则分域部署时前端读不到续期令牌
                // X-Export-Rows：同步导出的总行数，前端据此提示「共 N 条」，不声明则跨域读不到
                'Access-Control-Expose-Headers'    => 'X-Trace-Id, traceparent, Server-Timing, X-Refresh-Token, X-Export-Rows',
            ];
        }

        // 带 Origin 的响应必须声明 Vary，否则中间缓存可能把「未放行来源」的响应
        // 复用给「已放行来源」。无 Origin（同源请求）时无需声明。
        if ((string)$request->header('Origin', '') !== '') {
            $headers['Vary'] = 'Origin';
        }

        return $response->withHeaders($headers);
    }

    /**
     * 命中白名单则返回原样回显的 Origin；未命中返回空串。
     *
     * 不返回 `*`：回显具体来源才能与 `Vary: Origin` 配合，也便于审计到底放行了谁。
     */
    private static function allowedOrigin(Request $request): string
    {
        return self::matchOrigin((string)$request->header('Origin', ''));
    }

    /**
     * 白名单匹配（不依赖 `Webman\Http\Request`，供非 HTTP 中间件场景复用）。
     *
     * SSE 推送进程是裸 TCP 自己写响应头（`process/Sse.php`），拿不到中间件链，
     * 但它**照样受 CORS 约束**：开发环境默认由 Vite 代理成同源（`VITE_SSE_URL=/sse/stream`），
     * 只有直连 `hostname:8788` 时才是跨域 —— 那种情况下少一个
     * `Access-Control-Allow-Origin` 就会得到 `net::ERR_FAILED 200 (OK)`（curl 看不出问题）。
     * 白名单只有这一处，两条链路认的是同一份 `.env` 的 `CORS_ORIGIN`。
     */
    public static function matchOrigin(string $origin): string
    {
        if ($origin === '') {
            return '';
        }

        $allow = (string)config('plugin.cccms.cors.origin', '');
        if ($allow === '') {
            return '';
        }

        foreach (explode(',', $allow) as $item) {
            $item = trim($item);
            // Origin 按 RFC 6454 大小写不敏感，用 strcasecmp 比较
            if ($item !== '' && strcasecmp($item, $origin) === 0) {
                return $origin;
            }
        }

        return '';
    }

    /**
     * 本次请求的 ID：W3C 32 位小写 16 进制（如 `4bf92f3577b34da6a3ce929d0e0e4736`）。
     *
     * 生成逻辑已收敛到 {@see TraceContext}：格式必须与链路追踪一致，否则
     * trace id 无法在 OTel 采集端与 `sys_log` 之间 join。**不接受客户端传入**
     * （除上游 `traceparent` 的标准传播外）—— 请求级 ID 由服务端掌握，
     * 才能保证每条日志都有、且不会被伪造。
     */

    /**
     * 校验前端传来的关联 ID（action / session）。
     *
     * 只允许字母/数字与 `.` `_` `-`，且不超过 32 字节（与日志表列宽一致）：
     * 既挡住头注入，也避免写入时被截断成两个不同的 ID。不合法返回空串，
     * 该条日志就没有这个关联信息（不影响日志本身写入）。
     */
    private static function correlationId(mixed $raw): string
    {
        $value = trim((string)$raw);

        return preg_match('/^[A-Za-z0-9._-]{1,32}$/', $value) === 1 ? $value : '';
    }
}
