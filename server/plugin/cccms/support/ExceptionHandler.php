<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use Throwable;
use Webman\Exception\ExceptionHandlerInterface;
use Webman\Http\Request;
use Webman\Http\Response;

/** 统一异常处理：ApiException → Result 结构；其它异常 → 500（debug 下透出详情）。 */
final class ExceptionHandler implements ExceptionHandlerInterface
{
    public function report(Throwable $exception)
    {
        /*
         * 上报本身绝不能抛。
         *
         * `runtime/logs` 不可写（属主被 root 改掉、磁盘满）时 Monolog 的 StreamHandler
         * 会抛 UnexpectedValueException，于是「真正的异常」被「写日志失败的异常」顶掉：
         * 响应里只剩一串 "The exception occurred while attempting to log"，要查的那个错反而看不见。
         * 此时退回 PHP 自带的 error_log（进 php-fpm / webman 的标准错误输出），
         * 至少保留「哪个异常、什么消息」这两条定位信息。
         */
        try {
            Log::error((string)$exception);
        } catch (Throwable) {
            error_log('[exception] ' . get_class($exception) . ': ' . $exception->getMessage());
        }
    }

    public function render(Request $request, Throwable $exception): Response
    {
        if ($exception instanceof ApiException) {
            return Result::fail($exception->getMessage(), $exception->getCode(), $exception->getData());
        }

        $isDebug = (bool)config('app.debug', false);
        $isDb = $this->isDatabaseException($exception);

        // 生产环境保持安全语义：不把细节透给前端，只回「服务器内部错误」。
        // 调试态下：
        //   - 非数据库异常：直接透出原始 message；
        //   - 数据库异常：透出脱敏后的 SQLSTATE 描述（表/列不存在、连接被拒、超时等），
        //     既不缺失定位信息，也不把原始 SQL / 用户数据泄露给前端。
        $message = '服务器内部错误';
        if ($isDebug) {
            $message = $isDb ? $this->safeDbMessage($exception) : $exception->getMessage();
        }

        // 调试态额外附带完整定位信息，前端可在调试面板里展开查看。
        if ($isDebug) {
            $data = [
                'debug' => [
                    'class'   => get_class($exception),
                    'message' => $exception->getMessage(),
                    'file'    => $exception->getFile(),
                    'line'    => $exception->getLine(),
                    'trace'   => explode("\n", $exception->getTraceAsString()),
                ],
            ];
            return Result::fail($message, $isDb ? ErrorCode::DB_ERROR : ErrorCode::INTERNAL_ERROR, $data);
        }

        // 生产环境不改变响应结构（data 维持默认 null），只回安全文案。
        return Result::fail($message, $isDb ? ErrorCode::DB_ERROR : ErrorCode::INTERNAL_ERROR);
    }

    /** 是否为数据库异常（think-orm 包装后的异常仍是 PDOException 子类，消息里带 SQLSTATE） */
    private function isDatabaseException(Throwable $exception): bool
    {
        return $exception instanceof \PDOException
            || str_contains($exception->getMessage(), 'SQLSTATE[');
    }

    /**
     * 数据库异常的「安全可读」描述：去掉 SQLSTATE 前缀，并截断掉可能附带的原始 SQL，
     * 只保留「表/列不存在、连接被拒、超时」这类对开发者有用但不含用户数据的诊断信息。
     */
    private function safeDbMessage(Throwable $exception): string
    {
        $msg = preg_replace('/^SQLSTATE\[[^\]]*\]:\s*/u', '', $exception->getMessage());
        // 截到第一个换行或显式 `SQL:` 片段之前，避免回显完整语句与参数值。
        $msg = preg_split('/(?:\r?\n)|(?:\bSQL:\s)/u', (string)$msg)[0];
        $msg = trim((string)$msg);
        return $msg === '' ? '数据库错误' : $msg;
    }
}
