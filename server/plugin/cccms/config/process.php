<?php

declare(strict_types=1);

use plugin\cccms\process\Crontab;
use plugin\cccms\process\Queue;
use plugin\cccms\process\Sse;
use plugin\cccms\process\Websocket;

// 三个端口的唯一来源是 `config/ports.php`（同目录下的 HTTP 进程也从那里取）：
// 多实例部署只改 .env 的 CCCMS_INSTANCE，不要在这里写端口字面量，
// 否则两处各改各的，漏一处就是两个实例抢同一个端口。
// 用 require 而不是 require_once：该文件会被多处加载（它只返回数组）。
$ports = require base_path() . '/config/ports.php';

// SSE 端口：与 HTTP 分开，长连接必须独立进程（见 process/Sse.php 的类注释）
$ssePort = $ports['sse'];

// WebSocket 端口：与 SSE 分开 —— 一个端口只能跑一种应用层协议
$wsPort = $ports['ws'];

return [
    // 定时任务调度进程（仅 Linux/macOS 生效）
    'crontab' => [
        'handler'    => Crontab::class,
        'count'      => 1,
        'reloadable' => false,
    ],
    // 异步作业消费进程（仅 Linux/macOS 生效）
    // 与 crontab 分开：调度延迟不该被长作业拖住，反之亦然
    //
    // 按队列拆进程：导出是分钟级长任务，和「定时任务重试 / 终端命令 / 业务同步」混在
    // 一个进程里时，一条导出就会把后面所有作业堵住（handler 同步执行，无法被打断）。
    // 默认进程排除 export，导出作业使用独立进程 —— 互不干扰。
    // constructor 按位置传参（webman 的 Container::make() 会 array_values 后展开）。
    'job_queue' => [
        'handler'     => Queue::class,
        'count'       => 2,
        'reloadable'  => false,
        'constructor' => [
            ['exclude' => ['export']],
        ],
    ],
    'job_queue_export' => [
        'handler'     => Queue::class,
        'count'       => 1,
        'reloadable'  => false,
        'constructor' => [
            ['queues' => ['export']],
        ],
    ],
    // 实时推送（SSE）：裸 TCP 自己写 SSE 帧，见 process/Sse.php 的类注释
    'realtime_sse' => [
        'handler'    => Sse::class,
        'listen'     => 'tcp://' . $ports['bind'] . ':' . $ssePort,
        'count'      => 1,
        // 长连接进程不参与 reload（reload 会掐断所有在线连接），改配置请 restart
        'reloadable' => false,
    ],
    // 实时推送（WebSocket）：与 SSE 共用 Realtime 事件源，见 process/Websocket.php 的类注释
    'realtime_ws' => [
        'handler'    => Websocket::class,
        'listen'     => 'websocket://' . $ports['bind'] . ':' . $wsPort,
        'count'      => 1,
        'reloadable' => false,
    ],
];
