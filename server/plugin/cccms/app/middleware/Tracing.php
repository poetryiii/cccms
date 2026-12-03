<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\Tracing\Span;
use plugin\cccms\support\Tracing\TraceContext;
use plugin\cccms\support\Tracing\Tracer;
use Throwable;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 链路追踪入口（中间件链的**第一环**，在 `Cors` 之前）。
 *
 * ## 它解决什么
 *
 * 改造前只有"请求级 ID"：`sys_log` 里能按 trace_id 查到这条请求写过什么库，
 * 但**看不到这条请求在进程内/跨进程经过了哪些环节、各自花了多久**。
 * 出问题时只能看一条总耗时，无法回答"是数据库慢还是上游接口慢"。
 *
 * ## 为什么放在最外层
 *
 * 只有最外层才能覆盖完整生命周期（含 `Idempotency` 命中缓存直接返回的路径）。
 * 放在里面会让"缓存命中"的请求缺一段耗时，平均值失真。
 *
 * ## 与 `Cors` 的分工
 *
 * 本中间件只负责**生成/继承链路上下文**并开根 span；`Cors` 继续负责跨域头，
 * 并复用这里已经放到 `$request->traceId` 的值（`Cors` 单独使用时仍会自己生成，
 * 便于单测，也保证裸中间件链不会缺 ID）。
 */
class Tracing implements MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response
    {
        $enabled = (bool)config('plugin.cccms.trace.enabled', true);

        // 上游链路：网关或调用方带了 traceparent 就接上去，本服务成为链路中的一段。
        // 不接受客户端自带的 X-Trace-Id —— 那个值会进日志与审计链，可伪造的 ID 等于没有 ID。
        $incoming = (bool)config('plugin.cccms.trace.accept_remote', true)
            ? TraceContext::fromTraceparent((string)$request->header('traceparent', ''))
            : null;

        $serverSampled = self::shouldSample();
        $context       = $incoming ?? TraceContext::start($serverSampled);

        // 采样是容量决策，不接受客户端「强制采样」：继承 trace id / parent，
        // 但只有当上游与本服务都同意采样时才采。可信网关在前面统一决策时，
        // 可通过 OTEL_ACCEPT_REMOTE_SAMPLE=true 放行上游决定。
        if ($incoming !== null && !config('plugin.cccms.trace.accept_remote_sample', false)) {
            $context = $incoming->withSampled($incoming->sampled && $serverSampled);
        }

        $request->traceId  = $context->traceId;
        $request->spanId   = $context->spanId;
        $request->traceSampled = $context->sampled;

        if (!$enabled) {
            // 关掉采集时仍留 trace_id：日志与 sys_log 的关联不能因为关追踪而断掉
            $request->traceSampled = false;

            return $handler($request);
        }

        Tracer::begin($context);

        $span = Tracer::startSpan(
            sprintf('%s %s', $request->method(), '/' . ltrim($request->path(), '/')),
            Span::KIND_SERVER,
            [
                'http.method'  => $request->method(),
                'http.target'  => '/' . ltrim($request->path(), '/'),
                'http.route'   => self::routeOf($request),
                'service.name' => (string)config('plugin.cccms.trace.service_name', 'cccms'),
            ]
        );

        try {
            $response = $handler($request);

            $status = $response->getStatusCode();
            $span->setAttribute('http.status_code', $status);
            $status >= 500
                ? $span->setStatus(Span::STATUS_ERROR, 'HTTP ' . $status)
                : $span->setStatus(Span::STATUS_OK);

            $duration = $span->durationMs();

            return $response->withHeaders([
                // 回写 traceparent：浏览器 / 上游据此把这一段接到整条链路上
                'traceparent'    => $context->traceparent(),
                // `X-Trace-Id` 由内层 `Cors` 回写（它读的就是这里生成的 traceId）。
                // 两边都写会让响应头出现两个同名的值（`a7af…,a7af…`），
                // 浏览器按 `, ` 拼接后前端拿到的就不再是单个 ID。
                // 浏览器 DevTools 的 Network 面板直接显示耗时，不用装插件
                'Server-Timing'  => sprintf('total;dur=%.1f', $duration),
            ]);
        } catch (Throwable $e) {
            $span->recordException($e);
            throw $e;
        } finally {
            Tracer::end($span);
            // 放在 finally：无论成功、异常还是连接中断，本轮 span 都会落盘并清空，
            // 不会把状态留给下一个请求
            Tracer::flush();
        }
    }

    /**
     * 采样决策。
     *
     * 采样率 >= 1 时直接采（避免浮点比较把 1.0 判成不采）；
     * 否则按比例随机 —— 未采样的请求仍然生成 trace_id 并写日志，只是不导 span。
     */
    private static function shouldSample(): bool
    {
        $ratio = (float)config('plugin.cccms.trace.sample_ratio', 1.0);

        if ($ratio >= 1.0) {
            return true;
        }
        if ($ratio <= 0.0) {
            return false;
        }

        return mt_rand() / mt_getrandmax() <= $ratio;
    }

    /** 当前命中的路由目标（`controller::action`），成对的 span 才能一眼看出打的是哪个接口 */
    private static function routeOf(Request $request): string
    {
        $controller = $request->controller;
        if (!is_string($controller) || $controller === '') {
            return '';
        }

        return $controller . '::' . (string)$request->action;
    }
}
