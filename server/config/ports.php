<?php

declare(strict_types=1);

/**
 * 端口注册表：本项目三个端口的**唯一**定义处。
 *
 * ## 多实例部署怎么用
 *
 * 同一台机器上跑多份本项目时，不要去改 `config/process.php` 里的字面量，
 * 只给本实例的 `.env` 写一个实例号：
 *
 *   CCCMS_INSTANCE=1  →  HTTP 8787 / SSE 8788 / WS 8789
 *   CCCMS_INSTANCE=2  →  HTTP 8797 / SSE 8798 / WS 8799
 *   CCCMS_INSTANCE=3  →  HTTP 8807 / SSE 8808 / WS 8809
 *
 * 规律是 `base = 8787 + 10 × (实例号 - 1)`，SSE = base+1、WS = base+2。
 * 想脱离这套规律，用 `CCCMS_HTTP_PORT` / `CCCMS_SSE_PORT` / `CCCMS_WS_PORT` 单独覆盖。
 *
 * ## 为什么单独成一个文件
 *
 * 8787 原来写死在 `config/process.php`，8788 / 8789 写在
 * `plugin/cccms/config/process.php` —— 两处各读各的，加实例时必须记得同时改，
 * 漏一处就是两个实例抢同一个端口（先起的占着，后起的裸 TCP 直接
 * `Address already in use`）。收口到这里之后三处都从这里取，只有一份真相。
 *
 * ## 读取时机
 *
 * 三个入口（`start.php` / `windows.php` / `sse.php`）都是「先 Dotenv 加载 .env、
 * 再 loadAllConfig」，所以这里 `getenv()` 拿得到 `.env` 里的值。
 * config 在进程启动时读入、运行期不重读 —— 改完必须 restart。
 *
 * ## 注意
 *
 * 这个文件会被多处 `require`（不是 `require_once`）：里面**只能**返回数组，
 * 不要定义函数或类，否则第二次加载会报重复声明。
 */

// 上限 5000 是防御：base = 8787 + 10 × 4999 = 58777，仍在合法端口范围内
$instance = max(1, min(5000, (int)(getenv('CCCMS_INSTANCE') ?: 1)));
$base = 8787 + 10 * ($instance - 1);

return [
    // webman HTTP/API 主进程
    'http' => (int)(getenv('CCCMS_HTTP_PORT') ?: $base),

    // 实时推送 · SSE：裸 TCP 长连接，必须是独立进程（见 process/Sse.php 的类注释）
    'sse'  => (int)(getenv('CCCMS_SSE_PORT') ?: $base + 1),

    // 实时推送 · WebSocket：与 SSE 必须分开，一个端口只能跑一种应用层协议
    'ws'   => (int)(getenv('CCCMS_WS_PORT') ?: $base + 2),

    // 监听地址：默认只绑回环，对外一律交给 Nginx。
    // 需要局域网直连（调试、不经反代）才改成 0.0.0.0 —— 那等于把三个内部端口暴露出去。
    'bind' => (string)(getenv('CCCMS_HTTP_BIND') ?: '127.0.0.1'),
];
