<?php

declare(strict_types=1);

use plugin\cccms\app\controller\AuthController;
use plugin\cccms\app\controller\ObservabilityController;
use Webman\Route;

// 禁用默认路由（/controller/action 自动路由）：隐式接口无法被权限注解覆盖
Route::disableDefaultRoute();

// ---- 基础设施探针（不参与版本化）----
// 容器 HEALTHCHECK、负载均衡、Prometheus 抓取地址都配置在部署侧，
// 跟着接口版本走会让「升级框架」等于「改运维配置」，故这三个端点独立于 /v1 之外。
//   /ping    存活探针（不碰外部依赖）
//   /healthz 就绪探针（依赖故障 503）
//   /metrics Prometheus 文本格式
Route::get('/ping', [AuthController::class, 'ping']);
Route::get('/healthz', [ObservabilityController::class, 'healthz']);
Route::get('/metrics', [ObservabilityController::class, 'metrics']);

/*
 * 管理端接口统一挂 `/v1`。
 *
 * 为什么必须版本化：本框架支持从上游同步代码（`config/upgrade.php`），前后端版本
 * 不可能永远同步。没有版本前缀时，一次字段改名就会让所有已部署项目在升级后中断，
 * 且没有「新旧并存」的过渡窗口。
 *
 * 版本策略：破坏性变更才升大版本（`/v2`），新旧并行至少一个发布周期；
 * 新增可选字段不升版本（见 server/README.md 的「接口约定」）。
 */
Route::group('/v1', static function (): void {
    // 管理端路由表（含代码生成器产出的模块路由）
    require __DIR__ . '/routes/admin.php';
});
