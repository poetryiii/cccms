<?php

declare(strict_types=1);

namespace plugin\cccms\app\middleware;

use plugin\cccms\support\UploadBootstrap;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * multipart 上传前兜底「上传临时目录」。
 *
 * ## 为什么必须是中间件
 *
 * workerman 对 multipart 的解析是**惰性**的：`Request` 构造时不碰 body，
 * 等第一次 `$request->post()` / `file()` 才解析，落临时文件那一步用
 * `tempnam(Http::uploadTmpDir(), 'workerman.upload.')`。目录一旦失效
 * （被清掉 / 只读 / 写满），`tempnam()` 会回退系统临时目录并抛 notice，
 * 被 webman 的错误处理器转成 500：
 *
 *   `tempnam(): file created in the system's temporary directory`
 *
 * 实际解析点在 `Xss` 中间件里（它先读 post），所以本中间件要排在它外面，
 * 才能在**本次请求内**把目录修好 —— 启动期巡检（见 `UploadBootstrap`）慢一拍，
 * 至少会牺牲一次上传。
 *
 * ## 为什么不是每个请求都检查
 *
 * 只有 `multipart/form-data` 才会走 tempnam（urlencoded 与 JSON 都在内存里解析）。
 * 这里只读一个请求头，普通接口零额外开销。
 */
class UploadTmpGuard implements MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response
    {
        $type = strtolower((string)$request->header('content-type', ''));
        if (str_contains($type, 'multipart/form-data')) {
            UploadBootstrap::ensure();
        }

        return $handler($request);
    }
}
