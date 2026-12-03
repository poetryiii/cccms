<?php

declare(strict_types=1);

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\Result;
use support\Log;
use Webman\Http\Request;
use Webman\Route;

/*
 * 404 兜底：统一 JSON 结构。
 *
 * 这里的「自曝路径」是刻意为之：未匹配路由时把 **请求方法 + 路径** 回显出来，
 * 并落一行 WARNING 到 `route` channel（`runtime/logs/route-YYYY-MM-DD.log`，保留 7 天），
 * 便于排查「前端/三方调用了不存在的接口」（此前统一返回「接口不存在」，只能靠猜是哪一条）。
 *
 * 为什么不用 `@file_put_contents(..., FILE_APPEND)`：无轮转（扫描器打满后没人敢删）、
 * 多进程并发追加可能交错半行、失败被 `@` 吞掉完全无感知。日志写入失败仍不影响响应。
 */
Route::fallback(function (Request $request) {
    try {
        Log::channel('route')->warning(sprintf(
            '%s %s referer=%s ua=%s',
            $request->method(),
            $request->uri(),
            (string)$request->header('referer', '-'),
            (string)$request->header('user-agent', '-')
        ));
    } catch (\Throwable) {
        // 日志失败不影响 404 响应
    }

    return Result::fail('接口不存在：' . $request->method() . ' ' . $request->path(), ErrorCode::NOT_FOUND);
});
