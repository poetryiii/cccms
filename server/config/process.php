<?php

declare(strict_types=1);

/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

use support\Log;
use support\Request;
use app\process\Http;

global $argv;

// 端口统一定义在 `config/ports.php`（多实例按 CCCMS_INSTANCE 推导），这里只取结果。
// 用 require 而不是 require_once：ports.php 会被多处加载，require_once 第二次返回 true 而不是数组。
$ports = require base_path() . '/config/ports.php';

return [
    'webman' => [
        'handler' => Http::class,
        // 监听地址与端口都来自 ports.php：默认只绑回环，对外交给 Nginx
        'listen' => 'http://' . $ports['bind'] . ':' . $ports['http'],
        'count' => cpu_count() * 4,
        'user' => '',
        'group' => '',
        'reusePort' => false,
        'eventLoop' => '',
        'context' => [],
        'constructor' => [
            'requestClass' => Request::class,
            'logger' => Log::channel('default'),
            'appPath' => app_path(),
            'publicPath' => public_path()
        ]
    ],
    // File update detection and automatic reload
    'monitor' => [
        'handler' => app\process\Monitor::class,
        'reloadable' => false,
        'constructor' => [
            // Monitor these directories
            'monitorDir' => array_merge([
                app_path(),
                config_path(),
                base_path() . '/process',
                base_path() . '/support',
                base_path() . '/resource',
                base_path() . '/.env',
            ], glob(base_path() . '/plugin/*/app'), glob(base_path() . '/plugin/*/config'), glob(base_path() . '/plugin/*/api')),
            // Files with these suffixes will be monitored
            'monitorExtensions' => [
                'php', 'html', 'htm', 'env'
            ],
            /*
             * Windows 也要开文件监控（原先写 `DIRECTORY_SEPARATOR === '/'`，Windows 下等于永远关闭）。
             *
             * 关掉的后果不是「慢一点」，是**改了代码不生效**：webman 是常驻进程，代码只在 worker
             * 启动时加载一次，而 Windows 上又不能用 `start.php reload`，于是每次改动都得手工
             * taskkill 整棵进程树再拉起来。忘记重启就是「代码明明是新的，线上还是旧提示」，
             * 排查时极容易误判成逻辑 bug（真实踩过：一个提示文案对不上，查了两轮才发现跑的是旧进程）。
             *
             * 只在调试态开（`APP_DEBUG=true`）：生产环境该靠发布流程重启，不需要每秒扫一遍目录，
             * 而且自动重启会打断正在处理的请求。`-d`（守护方式）启动时也一律不开。
             */
            'options' => [
                'enable_file_monitor' => !in_array('-d', $argv)
                    && (DIRECTORY_SEPARATOR === '/' || filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOLEAN)),
                // 内存监控依赖 /proc，Windows 没有，保持关闭
                'enable_memory_monitor' => DIRECTORY_SEPARATOR === '/',
            ]
        ]
    ]
];
