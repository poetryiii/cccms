<?php

declare(strict_types=1);

/**
 * CCCMS 后端测试运行器（零依赖）。
 *
 * 没有引入 PHPUnit：本项目的测试对象是**纯逻辑与少量需要数据库的判定**
 * （Cron 匹配、权限节点规范、CSV、数据规则体检），一个 200 行的运行器足够，
 * 也避免 CI 里多一层依赖。需要 PHPUnit 的高级特性（mock / dataProvider）时再迁移。
 *
 * 用法：
 *   php tests/run.php            # 全部
 *   php tests/run.php Cron       # 只跑名字包含 Cron 的用例
 *
 * 需要数据库的用例在数据库不可用时**自动跳过**（本地无库也能跑）。
 * 退出码：有失败 → 1，否则 0（可直接用于 CI）。
 *
 * **CI 必须让集成用例真跑**：设 `CCCMS_TEST_REQUIRE_SERVICES=1` 后，
 * 「跳过」会升级为「失败」——否则 CI 里服务没起好时用例会静默全绿，
 * 安全链路（登录双维度锁定、租户边界）等于没有回归保护。
 */

require __DIR__ . '/../vendor/autoload.php';

use think\facade\Db;

/*
 * 单实例锁：用例会**写真实库**，而且多个套件共用同一批固定标识 ——
 * `BackupTest` / `JobQueueTest` / `ExportTaskTest` 都用 `user_id = 99999`，
 * 备份用例还固定建 `sys_itest_backup` 表。
 *
 * 两个测试进程同时跑，就会互相 drop 表、删记录，表现为完全摸不着头脑的随机失败：
 * 「备份不存在」「备份记录应写入 file_path（空值说明归档没有落盘）」「期望 2，实际 3」。
 * （2026-11-15 实测：同时跑 `备份` 和 `导出` 两个过滤套件，之后的整轮跑红 5 条。）
 *
 * 所以在入口挡住并发：拿不到独占锁就明确拒绝，而不是让用例互相踩。
 * 锁随进程退出由 OS 释放，进程被 kill 也不会留下死锁。
 */
$lockFile   = __DIR__ . '/../runtime/tests-run.lock';
$lockHandle = null;

if (!is_dir(dirname($lockFile))) {
    @mkdir(dirname($lockFile), 0775, true);
}

$lockHandle = @fopen($lockFile, 'c');
if ($lockHandle === false) {
    fwrite(STDERR, "无法创建测试锁文件（{$lockFile}）：请确认 runtime/ 可写\n");
    exit(1);
}

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    // PID 单独放一个文件：Windows 上被 flock 独占的文件，别的进程读不到内容
    $holder = trim((string)@file_get_contents($lockFile . '.pid'));
    fwrite(STDERR, "\n"
        . '拒绝启动：已有另一个测试进程在跑' . ($holder !== '' ? "（PID {$holder}）" : '') . "。\n"
        . "测试会写真实库（sys_itest_* 隔离表、sys_db_backup / export_task 里 user_id=99999 的行），\n"
        . "并发跑会互相污染，症状是随机的「备份不存在」「期望 2 实际 3」。\n"
        . "等它跑完再试；确实要并行，就让两边指向不同的库（DB_DATABASE）。\n\n");
    exit(1);
}

@file_put_contents($lockFile . '.pid', (string)getmypid());
register_shutdown_function(static function () use ($lockFile, $lockHandle): void {
    @unlink($lockFile . '.pid');
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
    }
});

/*
 * 先加载 .env —— 与 webman 启动流程（`support/bootstrap.php` 里的 createUnsafeMutable）一致。
 *
 * 必须在读 `plugin/cccms/config/database.php` 之前：那份配置用 getenv() 取库名，
 * 环境变量缺失时会回落到默认库 `cccms`。本地真实库若不同，
 * 需库用例就会连到**另一个库**上：要么报「表不存在」，要么静默跳过 —— 后者更难发现
 */
$envDir = dirname(__DIR__);
if (class_exists(Dotenv\Dotenv::class) && is_file($envDir . '/.env')) {
    Dotenv\Dotenv::createUnsafeMutable($envDir)->load();
}

// 审计链 v2 起用 HMAC-SHA256，写入需要签名密钥。测试环境固定一个：
// 不设的话 `LogChain::write()` 会走「降级普通插入」分支，链相关用例全部失效
// （表现为「row_hash 应写入」失败，而不是报错，很容易被误读成库结构问题）。
// 生产环境由 `SecurityBootstrap` 强制要求真实密钥，未配置直接拒绝启动。
putenv('AUDIT_SIGNING_KEY=cccms-test-only-signing-key');

// 初始化 think-orm 连接（与 webman worker 启动时 DatabaseBootstrap 做的事一致）。
// 测试运行器不经过 webman 的启动流程，这里显式注入，让「需库」的集成测试
// 在 CI（MySQL 服务就绪）下真正执行，而不是永远跳过；本地无库时由 dbAvailable() 自动跳过。
$dbConfigFile = __DIR__ . '/../plugin/cccms/config/database.php';
if (is_file($dbConfigFile)) {
    Db::setConfig((array)require $dbConfigFile);
}

// 加载 webman 配置仓库，让 support\Redis 在 CLI 下与 worker 启动行为一致
// （依赖 Redis 的用例因此能真正执行，而不是永远跳过）。Redis 服务不可用时
// 相关用例会自行降级，其余用例不受影响。
try {
    \Webman\Config::load(__DIR__ . '/../config');
} catch (Throwable) {
    // 配置加载失败：Redis 相关用例自行跳过
}



final class Suite
{
    public static int $passed = 0;
    public static int $failed = 0;
    public static int $skipped = 0;
    /** @var array<int,string> */
    public static array $failures = [];
    public static string $group = '';
    /** @var string|null 过滤器（命令行参数） */
    public static ?string $filter = null;
    private static ?bool $dbReady = null;

    public static function dbAvailable(): bool
    {
        if (self::$dbReady !== null) {
            return self::$dbReady;
        }

        try {
            Db::query('SELECT 1');
            self::$dbReady = true;
        } catch (Throwable) {
            self::$dbReady = false;
        }

        return self::$dbReady;
    }

    public static function color(string $text, string $color): string
    {
        // Windows 老终端不支持 ANSI，简单探测后回退为无色
        if (DIRECTORY_SEPARATOR === '\\' && getenv('ANSICON') === false && getenv('WT_SESSION') === false) {
            return $text;
        }

        $map = ['green' => '32', 'red' => '31', 'yellow' => '33', 'cyan' => '36', 'gray' => '90'];

        return "\033[" . ($map[$color] ?? '0') . 'm' . $text . "\033[0m";
    }
}

function suite(string $name): void
{
    Suite::$group = $name;
    echo "\n" . Suite::color('■ ' . $name, 'cyan') . "\n";
}

/**
 * 依赖服务是否**必须**可用：CI 里设 `CCCMS_TEST_REQUIRE_SERVICES=1`，
 * 此时「跳过」按失败处理（详见文件头说明）。
 */
function requireServices(): bool
{
    $raw = strtolower((string)getenv('CCCMS_TEST_REQUIRE_SERVICES'));

    return in_array($raw, ['1', 'true', 'on', 'yes'], true);
}

/**
 * 用例内部主动跳过（服务可用、但前置条件不满足，例如库已连上但表还没建）。
 *
 * 用异常实现：断言函数都在用例中段调用，只有抛出才能从任意位置终止。
 */
final class SkippedTest extends RuntimeException
{
}

/** 跳过当前用例（要求依赖服务时记为失败，与 skipNeedsService 同口径） */
function skipTest(string $reason): never
{
    throw new SkippedTest($reason);
}

/**
 * 表不存在则跳过当前用例。
 *
 * 与 `test(..., true)` 的区别：那个只看「数据库是否可连」，而刚建库、还没跑
 * `cccms:db-upgrade` 时连接是通的、表却是空的 —— 直接跑会抛 1146，
 * 看着像用例坏了，其实只是环境没初始化。
 */
function requireTable(string $table): void
{
    if (!Suite::dbAvailable()) {
        skipTest('数据库不可用');
    }

    try {
        Db::query('SELECT 1 FROM `' . $table . '` LIMIT 1');
    } catch (Throwable $e) {
        // 带上真实报错：库名/连接错了也是 1146，只写「表不存在」会把人引到 db-upgrade 上去
        $database = (string)(Db::query('SELECT DATABASE() AS db')[0]['db'] ?? '?');
        skipTest("表 {$table} 不可用（库 {$database}：" . $e->getMessage() . '）');
    }
}

/** 跳过一条需要依赖服务的用例：要求服务时记为失败，否则记为跳过 */
function skipNeedsService(string $name, string $reason): void
{
    if (requireServices()) {
        Suite::$failed++;
        Suite::$failures[] = "[{$name}] 依赖服务不可用（{$reason}），而本次运行要求服务必须可用";

        echo '  ' . Suite::color('✗', 'red') . " {$name}（{$reason}，本次要求服务必须可用）\n";

        return;
    }

    Suite::$skipped++;
    echo '  ' . Suite::color('○ 跳过', 'gray') . " {$name}（{$reason}）\n";
}

/**
 * 注册一个用例。
 *
 * @param callable():void $fn
 * @param bool            $requiresDb 需要数据库；不可用时跳过
 */
function test(string $name, callable $fn, bool $requiresDb = false): void
{
    if (Suite::$filter !== null && stripos($name, Suite::$filter) === false && stripos(Suite::$group, Suite::$filter) === false) {
        return;
    }

    if ($requiresDb && !Suite::dbAvailable()) {
        skipNeedsService($name, '数据库不可用');
        return;
    }

    try {
        $fn();
        Suite::$passed++;
        echo '  ' . Suite::color('✓', 'green') . " {$name}\n";
    } catch (SkippedTest $e) {
        skipNeedsService($name, $e->getMessage());
    } catch (Throwable $e) {
        Suite::$failed++;
        Suite::$failures[] = "[{$name}] " . $e->getMessage();
        echo '  ' . Suite::color('✗', 'red') . " {$name}\n";
        echo '      ' . Suite::color($e->getMessage(), 'red') . "\n";
    }
}

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function ok(bool $condition, string $message = '断言失败'): void
{
    if (!$condition) {
        fail($message);
    }
}

function same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        fail(($message !== '' ? $message . ' — ' : '')
            . '期望 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true));
    }
}

function contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        fail(($message !== '' ? $message . ' — ' : '') . '未找到 ' . var_export($needle, true));
    }
}

// ---------------------------------------------------------------------
// 载入用例文件（每个文件返回一个注册闭包）
// ---------------------------------------------------------------------

// 夹具工厂：需要库的用例统一用它做「标记隔离 + 一定有清理」，见 support/Fixture.php
require_once __DIR__ . '/support/Fixture.php';
// 源码断言助手（主类 + 它组合的 trait），见 support/logic-source.php
require_once __DIR__ . '/support/logic-source.php';

$filter = $argv[1] ?? null;
Suite::$filter = $filter !== null && $filter !== '' ? $filter : null;

$files = glob(__DIR__ . '/cases/*.php') ?: [];
sort($files);

foreach ($files as $file) {
    $register = require $file;
    if (is_callable($register)) {
        $register();
    }
}

echo "\n" . str_repeat('-', 56) . "\n";
echo sprintf(
    "通过 %s，失败 %s，跳过 %s%s\n",
    Suite::color((string)Suite::$passed, 'green'),
    Suite::$failed > 0 ? Suite::color((string)Suite::$failed, 'red') : '0',
    (string)Suite::$skipped,
    $filter ? "（过滤：{$filter}）" : ''
);

if (Suite::$failed > 0) {
    echo "\n" . Suite::color('失败详情：', 'red') . "\n";
    foreach (Suite::$failures as $failure) {
        echo '  - ' . $failure . "\n";
    }
    exit(1);
}

// 要求依赖服务可用时，「跳过」也视为失败：CI 里服务没起好不该静默全绿
if (requireServices() && Suite::$skipped > 0) {
    echo "\n" . Suite::color(
        '本次运行要求依赖服务必须可用，但有 ' . Suite::$skipped . ' 条用例被跳过（MySQL / Redis 没起好？）',
        'red'
    ) . "\n";
    exit(1);
}

exit(0);
