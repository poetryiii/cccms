<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Support;

use PHPUnit\Framework\TestCase as BaseTestCase;
use think\facade\Db;
use Throwable;

/**
 * 需要数据库的用例基类：**每个用例一个事务，跑完回滚**。
 *
 * ## 为什么必须回滚
 *
 * 自研 runner 的集成用例共享同一个库，靠"标记 + 用完删"隔离：并行跑会互相污染，
 * 中途失败还会留下脏数据（下一次运行看到的是上一个版本的残留）。
 * 事务回滚把隔离交给数据库：用例怎么写都不会留下痕迹，`--process-isolation` 之外
 * 也能放心并发（不同连接互不可见）。
 *
 * ## 使用方式
 *
 * ```php
 * final class UserLogicTest extends DatabaseTestCase
 * {
 *     public function test_something(): void
 *     {
 *         $user = UserFactory::create(['status' => 0]);   // 写在事务里
 *         self::assertSame(0, (int)$user['status']);
 *     }
 * }
 * ```
 *
 * 库不可用时用例**跳过**而不是失败：本地没有 MySQL 也应该能跑纯单元测试。
 * CI 里用 `CCCMS_TEST_REQUIRE_SERVICES=1` 把跳过升级为失败（与 run.php 同口径）。
 */
abstract class DatabaseTestCase extends BaseTestCase
{
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::dbAvailable()) {
            if (self::servicesRequired()) {
                self::fail('数据库不可用，而本次运行要求依赖服务必须可用（CCCMS_TEST_REQUIRE_SERVICES=1）');
            }
            self::markTestSkipped('数据库不可用');
        }

        Db::startTrans();
        $this->inTransaction = true;
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction) {
            try {
                Db::rollback();
            } catch (Throwable) {
                // 连接已断开时回滚也会抛：用例结果比"清理失败"更重要
            }
            $this->inTransaction = false;
        }

        parent::tearDown();
    }

    protected static function dbAvailable(): bool
    {
        try {
            Db::query('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    protected static function servicesRequired(): bool
    {
        return in_array(strtolower((string)getenv('CCCMS_TEST_REQUIRE_SERVICES')), ['1', 'true', 'on', 'yes'], true);
    }

    /** 表不存在时跳过（刚建库、还没跑 db-upgrade 的环境） */
    protected static function requireTable(string $table): void
    {
        try {
            Db::query('SELECT 1 FROM `' . $table . '` LIMIT 1');
        } catch (Throwable $e) {
            if (self::servicesRequired()) {
                self::fail("表 {$table} 不可用：" . $e->getMessage());
            }
            self::markTestSkipped("表 {$table} 不可用（先执行 cccms:db-upgrade）");
        }
    }
}
