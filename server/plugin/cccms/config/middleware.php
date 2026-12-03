<?php

declare(strict_types=1);

use plugin\cccms\app\middleware\CheckAuth;
use plugin\cccms\app\middleware\CheckLogin;
use plugin\cccms\app\middleware\ClientProfile;
use plugin\cccms\app\middleware\Cors;
use plugin\cccms\app\middleware\Idempotency;
use plugin\cccms\app\middleware\Maintenance;
use plugin\cccms\app\middleware\OperationLog;
use plugin\cccms\app\middleware\RateLimit;
use plugin\cccms\app\middleware\ResponseEncode;
use plugin\cccms\app\middleware\Tracing;
use plugin\cccms\app\middleware\Xss;

return [
    '' => [
        // 链路追踪必须最外层：只有它能看到完整生命周期（含幂等命中缓存的短路返回）
        Tracing::class,
        // 上传临时目录兜底（UploadTmpGuard）不看插件归属，统一挂在 config/middleware.php
        // 的 '@' 键上 —— 那是唯一拼在所有插件链最外层的插槽，且必须早于 Xss
        Cors::class,
        Xss::class,
        CheckLogin::class,
        // 限流必须在 CheckLogin 之后：计数键需要 $request->user（用户 + 路由）
        RateLimit::class,
        // 维护模式必须在 CheckLogin 之后：它依赖 $request->user 判断是否超管
        Maintenance::class,
        CheckAuth::class,
        ResponseEncode::class,
        // 设备画像：在 OperationLog 之前，把「网站眼里的你」富化结果挂到 $request，
        // 供 OperationLog 落库（见 ClientProfile::process）
        ClientProfile::class,
        // 操作日志在幂等之前：重放也要留痕（否则"这次点击没生效"无从解释）
        OperationLog::class,
        // 含 `Idempotency-Key` 的写请求只真正执行一次；必须最内层，才能缓存到最终响应体
        Idempotency::class,
    ],
];
