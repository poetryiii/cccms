<?php

declare(strict_types=1);

namespace plugin\cccms\support\Log;

use Monolog\Processor\ProcessorInterface;
use Webman\Http\Request;

/**
 * 把「当前请求的身份」写进每条日志的 `extra`。
 *
 * ## 为什么需要
 *
 * 自研的三段 ID（`trace_id` / `action_id` / `session_id`）此前只出现在**响应体**和
 * 数据库的 `sys_log` 里，进程日志（`runtime/logs/*.log`）里一条都没有 —— 于是
 * 「用户报了一个操作 ID」和「服务器上那行错误日志」之间缺少可 join 的键，
 * 排查只能靠时间戳猜。接日志聚合（Loki / ELK）后这个缺口会被放大：
 * 一堆没有标识的日志行，聚起来也只能全文搜索。
 *
 * ## 边界
 *
 * - 只在**有请求上下文**时补充；CLI（crontab / 队列 / 命令）下原样返回，
 *   不制造空字段噪音；
 * - 不写任何入参 / 出参内容：日志聚合系统的访问面通常比数据库宽，
 *   密钥与业务数据不该因此多一处落点；
 * - 字段名与 `sys_log` 表保持一致，同一次请求在两处能对上。
 */
final class RequestContextProcessor implements ProcessorInterface
{
    /**
     * @param  array<string,mixed> $record
     * @return array<string,mixed>
     */
    public function __invoke(array $record): array
    {
        if (!function_exists('request')) {
            return $record;
        }

        try {
            $request = request();
        } catch (\Throwable) {
            return $record;
        }

        if (!$request instanceof Request) {
            return $record;
        }

        $extra = [
            'trace_id'   => (string)($request->traceId ?? ''),
            // span_id 让同一请求内的多条日志也能落到"链路的哪一段"：
            // trace_id 只回答"哪个请求"，span_id 才回答"请求里哪一步"
            'span_id'    => (string)($request->spanId ?? ''),
            'sampled'    => (bool)($request->traceSampled ?? false),
            'action_id'  => (string)($request->actionId ?? ''),
            'session_id' => (string)($request->sessionId ?? ''),
            'method'     => $request->method(),
            'path'       => '/' . ltrim($request->path(), '/'),
        ];

        $user = $request->user;
        if ($user !== null) {
            $extra['user_id'] = (int)($user->id ?? 0);
        }

        $build = trim((string)$request->header('X-Client-Build', ''));
        if ($build !== '') {
            $extra['client_build'] = $build;
        }

        // 已有同名字段时以处理器为准：调用点偶尔会手写 trace_id，写错了不该覆盖真实值
        $record['extra'] = array_merge((array)($record['extra'] ?? []), $extra);

        return $record;
    }
}
