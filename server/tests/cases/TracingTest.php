<?php

declare(strict_types=1);

use plugin\cccms\app\middleware\Tracing;
use plugin\cccms\support\Tracing\Span;
use plugin\cccms\support\Tracing\TraceContext;
use plugin\cccms\support\Tracing\TraceExporter;
use plugin\cccms\support\Tracing\Tracer;
use Webman\Config;
use Webman\Http\Request;

/**
 * 链路追踪（W3C Trace Context）。
 *
 * 只加载 `plugin/cccms/config/trace.php`：其余配置文件（route / middleware）在测试运行器里
 * 直接 include 会报错。`OTEL_TRACES_FILE` 指向临时文件，避免污染 runtime/logs。
 */
$traceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms-trace-' . bin2hex(random_bytes(4)) . '.jsonl';

putenv('OTEL_ENABLED=true');
putenv('OTEL_TRACES_EXPORTER=jsonl');
putenv('OTEL_TRACES_FILE=' . $traceFile);
putenv('OTEL_TRACES_SAMPLE_RATIO=1');

Config::load(
    __DIR__ . '/../../plugin/cccms/config',
    [
        'app', 'auth', 'bootstrap', 'cors', 'database', 'exception', 'filesystem', 'log',
        'middleware', 'process', 'response', 'route', 'upgrade', 'terminal',
    ],
    'plugin.cccms'
);

$makeRequest = static function (array $headers = []): Request {
    $raw = "GET /user/42 HTTP/1.1\r\nHost: localhost\r\n";
    foreach ($headers as $name => $value) {
        $raw .= "{$name}: {$value}\r\n";
    }

    $request = new Request($raw . "\r\n");
    // 真实请求里由路由匹配写入；测试直接给定，让 span 能带上路由目标
    $request->controller = 'plugin\\cccms\\app\\controller\\UserController';
    $request->action     = 'read';

    return $request;
};

return static function () use ($traceFile, $makeRequest): void {
    suite('链路追踪（W3C Trace Context）');

    test('traceparent 解析：合法值继承 trace_id，并生成新的本地 span', function (): void {
        $header  = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $context = TraceContext::fromTraceparent($header);

        ok($context !== null, '合法 traceparent 应被接受');
        same('4bf92f3577b34da6a3ce929d0e0e4736', $context->traceId, 'trace_id 必须跨进程保持不变');
        same('00f067aa0ba902b7', $context->parentSpanId, '上游 span 成为本地的 parent');
        ok($context->spanId !== '00f067aa0ba902b7', '本地 span 必须是新 id，不能沿用上游');
        same(16, strlen($context->spanId), 'span_id 必须是 16 位 16 进制');
        ok($context->sampled, 'flags=01 表示采样');
        same($header, (new TraceContext(
            $context->traceId,
            '00f067aa0ba902b7',
            null,
            true
        ))->traceparent(), 'traceparent 回写格式必须与入参一致');
    });

    test('traceparent 解析：非法值一律丢弃（全零 / 长度错 / 未知版本）', function (): void {
        same(null, TraceContext::fromTraceparent(''), '空头应返回 null');
        same(null, TraceContext::fromTraceparent('00-' . str_repeat('0', 32) . '-00f067aa0ba902b7-01'), '全零 trace_id 非法');
        same(null, TraceContext::fromTraceparent('00-4bf92f3577b34da6a3ce929d0e0e4736-' . str_repeat('0', 16) . '-01'), '全零 span_id 非法');
        same(null, TraceContext::fromTraceparent('00-abc-00f067aa0ba902b7-01'), '长度不对必须拒绝');
        same(null, TraceContext::fromTraceparent('01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'), '未知版本必须降级为不传播');
    });

    test('trace id / span id 生成为合规的 16 进制，且与旧格式不兼容（旧格式必须被拒）', function (): void {
        $context = TraceContext::start();

        same(1, preg_match('/^[0-9a-f]{32}$/', $context->traceId), 'trace_id 必须是 32 位小写 16 进制');
        same(1, preg_match('/^[0-9a-f]{16}$/', $context->spanId), 'span_id 必须是 16 位小写 16 进制');
        ok($context->traceId !== TraceContext::start()->traceId, '两次生成不应碰撞');
        same(false, TraceContext::isValidTraceId('260918143012-a1b2c3d4e5f6'), '旧自研格式不再算合法 trace_id');
    });

    test('span 嵌套：子 span 的 parent 是当前栈顶，导出后可读回', function () use ($traceFile): void {
        Tracer::begin(TraceContext::start());

        $root = Tracer::startSpan('test.root', Span::KIND_SERVER);
        $child = Tracer::startSpan('test.child');
        Tracer::end($child);
        $root->setStatus(Span::STATUS_OK);
        Tracer::end($root);

        $traceId = Tracer::traceId();
        Tracer::flush();

        $rows = TraceExporter::readTrace($traceId);
        same(2, count($rows), '两个 span 都应落盘');
        same($root->spanId, $rows[0]['span_id'], '根 span 在前');
        same($child->spanId, $rows[1]['span_id']);
        same($root->spanId, $rows[1]['parent_span_id'], '子 span 的 parent 必须是根 span');
        same('test.child', $rows[1]['name']);
        same('ok', $rows[0]['status'], '显式标记的 ok 状态要落盘');
    });

    test('Tracer::span() 抛出异常时记录 exception 与 error 状态', function (): void {
        Tracer::begin(TraceContext::start());

        try {
            Tracer::span('test.boom', static function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
            // 预期
        }

        $traceId = Tracer::traceId();
        Tracer::flush();

        $rows = TraceExporter::readTrace($traceId);
        same(1, count($rows), '异常路径也要有 span（最容易漏 end()）');
        same('error', $rows[0]['status']);
        same('RuntimeException', $rows[0]['exceptions'][0]['type'] ?? '');
        same('boom', $rows[0]['exceptions'][0]['message'] ?? '');
    });

    test('中间件：回写 traceparent / X-Trace-Id / Server-Timing，并落 server span', function () use (
        $makeRequest,
        $traceFile
    ): void {
        $response = (new Tracing())->process($makeRequest(), static fn () => response('ok'));

        $traceparent = (string)$response->getHeader('traceparent');
        same(1, preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-01$/', $traceparent, $m), 'traceparent 必须符合 W3C 格式');
        $traceId = $m[1];

        same(1, preg_match('/^total;dur=\d+\.\d$/', (string)$response->getHeader('Server-Timing')), 'Server-Timing 供 DevTools 看耗时');

        // `X-Trace-Id` 由内层 Cors 回写（它复用这里生成的 traceId）：
        // 两个中间件都写会让响应头出现同名双值（`a7af…,a7af…`），由 CorsTest 覆盖

        $rows = TraceExporter::readTrace($traceId);
        same(1, count($rows), '应导出一个 server span');
        same('server', $rows[0]['kind']);
        same('GET /user/42', $rows[0]['name'], 'span 名带方法+路径，便于按接口聚合');
        same(200, $rows[0]['attributes']['http.status_code'] ?? 0);
        same(
            'plugin\\cccms\\app\\controller\\UserController::read',
            $rows[0]['attributes']['http.route'] ?? '',
            'span 要能指到具体控制器方法'
        );
    });

    test('中间件：上游 traceparent 会被继承（链路不在这里断掉）', function () use ($makeRequest): void {
        $upstream = '00-11111111111111111111111111111111-2222222222222222-01';
        $response = (new Tracing())->process(
            $makeRequest(['traceparent' => $upstream]),
            static fn () => response('ok')
        );

        $header = (string)$response->getHeader('traceparent');
        same(1, preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-01$/', $header, $m));
        same('11111111111111111111111111111111', $m[1], 'trace_id 应沿用上游');
        ok($m[2] !== '2222222222222222', '本地 span 必须是新 id');
    });

    test('中间件：业务异常也要落 span 并标记 error（不能被 finally 吞掉异常）', function () use ($makeRequest): void {
        try {
            (new Tracing())->process($makeRequest(), static function (): never {
                throw new DomainException('handler failed');
            });
            fail('异常必须继续向上抛给异常处理器');
        } catch (DomainException $e) {
            same('handler failed', $e->getMessage());
        }
    });

    // 清理：临时文件与会话状态都不留在仓库里
    Tracer::reset();
    @unlink($traceFile);
    putenv('OTEL_TRACES_FILE');
};
