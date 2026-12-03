<?php

declare(strict_types=1);

use plugin\cccms\app\middleware\UploadTmpGuard;

/**
 * 框架级全局中间件：键必须是 `'@'`。
 *
 * ## 为什么不是 `''`
 *
 * 本项目的每个插件都在
 * `plugin/<name>/config/middleware.php` 里声明了**自己的** `''` 链，请求匹配到哪个
 * 插件就用哪条链（见 `Webman\Middleware::getMiddleware()`）。而真正"所有插件都生效"
 * 的插槽只有 `instances['']['@']` —— 即这里的 `'@'` 键；它会被拼在每个插件链的最外层。
 *
 * 写成 `''` 只会落到 `instances['']['']` 上：那是「不归属任何插件的请求」用的链，
 * 插件路由一条都命中不到，中间件看起来注册成功却永远不执行。
 *
 * ## 这里放什么
 *
 * 只放**基础设施**类中间件：业务中间件按归属放进各插件的链，便于插件整体装卸。
 */
return [
    '@' => [
        // multipart 是懒解析的：`Xss` 一读 post()，workerman 就要 tempnam 落盘。
        // 上传临时目录失效会直接 500，所以它必须比任何插件链都先跑
        UploadTmpGuard::class,
    ],
];
