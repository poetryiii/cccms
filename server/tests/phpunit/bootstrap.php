<?php

declare(strict_types=1);

/**
 * PHPUnit 引导（与 `tests/run.php` 的环境口径保持一致）。
 *
 * 两套 runner 并存是有意的：
 *   - `tests/run.php`：零依赖、几百条纯逻辑用例、2 秒内跑完，做**提交前快速门禁**；
 *   - `tests/phpunit/`：需要 mock（`createMock`）、数据工厂与覆盖率统计的用例。
 *
 * 环境初始化必须同源，否则「runner 里绿、phpunit 里红」会变成每天一次的排查。
 * 这里只做三件事，与 run.php 完全一致：
 *   1. 载入 .env（webman 用 createUnsafeMutable，测试同理）；
 *   2. 固定审计签名密钥（缺失时链式写入会静默降级，用例会误判为"库结构不对"）；
 *   3. 初始化 think-orm 连接与 webman 配置仓库。
 */

require __DIR__ . '/../../vendor/autoload.php';

use think\facade\Db;

$serverDir = dirname(__DIR__, 2);

if (class_exists(Dotenv\Dotenv::class) && is_file($serverDir . '/.env')) {
    Dotenv\Dotenv::createUnsafeMutable($serverDir)->load();
}

putenv('AUDIT_SIGNING_KEY=cccms-phpunit-only-signing-key');

$dbConfigFile = $serverDir . '/plugin/cccms/config/database.php';
if (is_file($dbConfigFile)) {
    Db::setConfig((array)require $dbConfigFile);
}

try {
    \Webman\Config::load($serverDir . '/config');
} catch (Throwable) {
    // 配置加载失败：依赖 Redis 的用例自行跳过
}

// 基类与数据工厂不参与 PHPUnit 的测试发现（抽象类不会被收集，但工厂是普通类），
// 这里显式载入，避免每个用例文件再写一遍 require。
require_once __DIR__ . '/Support/TestCase.php';
require_once dirname(__DIR__) . '/factories/Factory.php';
foreach (glob(dirname(__DIR__) . '/factories/*Factory.php') ?: [] as $factory) {
    require_once $factory;
}
