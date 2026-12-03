<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\Degradation;
use plugin\cccms\support\I18n;
use support\Redis;
use Throwable;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 写请求的幂等重放：客户端带 `Idempotency-Key` 时，同一 key 只真正执行一次。
 *
 * 为什么需要：网关重试、用户双击、弱网重发都会把同一次提交发两遍。前端「写请求不重试」
 * 只是自律，挡不住网络层与用户行为；服务端必须能识别"这是同一次操作"。
 *
 * 语义（与 Stripe / IETF 草案一致）：
 *   - 只有写方法（POST/PUT/PATCH/DELETE）参与；GET 天然幂等，没必要缓存；
 *   - key 作用域 = 用户 + 方法 + 路径，不同接口复用同一个 key 互不影响；
 *   - 首次执行成功后，响应体按 key 缓存 24h，重放直接返回同一份响应（含状态码）；
 *   - 执行中重复到达 → 409（让客户端稍后重试，而不是并发执行两次）；
 *   - Redis 不可用时**退化为不幂等**并照常执行：宁可能重复，也不能因缓存故障拒绝所有写请求。
 *
 * 客户端范围：只给"用户主动提交"和"自动重试"两条路径加 key；列表刷新、轮询这类不需要。
 */
class Idempotency implements MiddlewareInterface
{
    /** 成功响应的缓存时长（秒） */
    private const TTL = 86400;

    /** 执行中的锁时长（秒）：超过这个时间说明进程已崩，允许重试 */
    private const LOCK_TTL = 30;

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function process(Request $request, callable $handler): Response
    {
        if (!in_array($request->method(), self::WRITE_METHODS, true)) {
            return $handler($request);
        }

        $key = trim((string)$request->header('Idempotency-Key', ''));
        if ($key === '') {
            return $handler($request);
        }

        if (preg_match('/^[A-Za-z0-9._-]{8,64}$/', $key) !== 1) {
            throw new ApiException(I18n::t('common.idempotency_key_invalid'), ErrorCode::PARAM_INVALID);
        }

        $scope = md5($request->method() . ' ' . $request->path());
        $user  = (int)($request->user->id ?? 0);
        $done  = 'cccms:idem:done:' . $user . ':' . $scope . ':' . $key;
        $lock  = 'cccms:idem:lock:' . $user . ':' . $scope . ':' . $key;

        // 同一个 key 换一份 body 是客户端 bug（通常是把 key 写死成常量）。
        // 静默返回上一次的响应比重复执行更难排查，所以把 body 摘要存进缓存并校验。
        $bodyHash = self::bodyHash($request);

        try {
            $cached = Redis::get($done);
            if (is_string($cached) && $cached !== '') {
                return self::replay($cached, $bodyHash);
            }

            if (!Redis::set($lock, '1', 'EX', self::LOCK_TTL, 'NX')) {
                throw new ApiException(I18n::t('common.request_processing'), ErrorCode::CONFLICT);
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Redis 不可用：退化为不幂等（见类注释最后一条），但必须留痕
            Degradation::mark('idempotency', 'lookup: ' . $e->getMessage());

            return $handler($request);
        }

        try {
            $response = $handler($request);

            if ($response->getStatusCode() < 400) {
                // **业务已经成功**，此处任何异常都不能冒出去：否则前端收到 500 后重试，
                // 而缓存又没写成，重试会真的再执行一次（重复下单 / 重复建用户）。
                try {
                    Redis::setex($done, self::TTL, (string)json_encode([
                        'request_hash' => $bodyHash,
                        'status'       => $response->getStatusCode(),
                        'headers'      => [
                            'Content-Type' => $response->getHeader('Content-Type') ?: 'application/json; charset=utf-8',
                        ],
                        'body'         => (string)$response->rawBody(),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                } catch (Throwable $e) {
                    Degradation::mark('idempotency', 'store: ' . $e->getMessage());
                }
            }

            return $response;
        } finally {
            try {
                Redis::del($lock);
            } catch (Throwable) {
                // 释放失败由 TTL 兜底
            }
        }
    }

    /**
     * 请求体摘要（sha1 hex）。
     *
     * 不要写 `sha1($request->rawBody())`：workerman 的 `rawBody()` 内部是 `substr()`，
     * 会把整个请求体**再复制一份**。上传接口的 body 动辄几十上百 MB，副本与 multipart
     * 解析时的临时副本叠加后，worker 的 memory_limit 很容易被顶爆；进程一旦因 OOM 退出，
     * 连接还没写出响应就被断开，nginx 侧只能给客户端 502（应用日志里看不到任何业务异常）。
     *
     * 这里改用 `rawBuffer()`（返回原字符串，不复制）分块喂给 hash，峰值只多出 1MB。
     * 摘要范围与 `rawBody()` 完全一致（头部结束符之后），缓存里的旧值仍然对得上。
     */
    private static function bodyHash(Request $request): string
    {
        $buffer = $request->rawBuffer();
        $headEnd = strpos($buffer, "\r\n\r\n");
        // 与 rawBody() 等价：找不到分隔符时偏移是 false + 4 = 4
        $offset = $headEnd === false ? 4 : $headEnd + 4;
        $length = strlen($buffer);

        $context = hash_init('sha1');
        for (; $offset < $length; $offset += 1048576) {
            hash_update($context, substr($buffer, $offset, 1048576));
        }

        return hash_final($context);
    }

    /** 重放缓存的响应（带上 `Idempotent-Replay` 便于排障时区分） */
    private static function replay(string $cached, string $bodyHash): Response
    {
        /** @var array{request_hash?:string,status?:int,headers?:array<string,string>,body?:string} $payload */
        $payload = (array)json_decode($cached, true);

        // 缓存一定带 request_hash（写入侧与这里同时上线）。缺失只可能是缓存被手工改过，
        // 按「不同请求」处理：宁可让调用方换 key 重试，也不把别人的响应返给它。
        $expected = (string)($payload['request_hash'] ?? '');
        if ($expected !== $bodyHash) {
            throw new ApiException(I18n::t('common.idempotency_key_reuse'), ErrorCode::CONFLICT);
        }

        return new Response(
            (int)($payload['status'] ?? 200),
            (array)($payload['headers'] ?? []) + ['Idempotent-Replay' => 'true'],
            (string)($payload['body'] ?? '')
        );
    }
}
