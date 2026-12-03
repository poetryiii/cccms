<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Integration;

use Tests\Factory\RoleFactory;
use Tests\Factory\UserFactory;
use Tests\PhpUnit\Support\DatabaseTestCase;
use think\facade\Db;

/**
 * 数据工厂 + 事务回滚。
 *
 * 这条用例同时验证两件事：
 *  1. 工厂造出来的行能通过库上的 CHECK 约束（默认值是"合法且平凡"的）；
 *  2. 用例结束后数据被回滚，不会污染同库的其它用例（并行 / 重复运行都安全）。
 */
final class FactoryTest extends DatabaseTestCase
{
    public function test_user_factory_creates_a_usable_account(): void
    {
        self::requireTable('sys_user');

        $user = UserFactory::create(['nickname' => '工厂用户']);

        self::assertGreaterThan(0, (int)$user['id']);
        self::assertSame('工厂用户', $user['nickname']);

        $row = Db::name('user')->where('id', $user['id'])->find();
        self::assertIsArray($row);
        self::assertSame(1, (int)$row['status']);
        // 密码必须是可用 bcrypt（登录链路要真走 password_verify）
        self::assertTrue(password_verify('Test@123456', (string)$row['password']));
    }

    public function test_role_factory_defaults_to_least_privilege(): void
    {
        self::requireTable('sys_role');

        $role = RoleFactory::create();

        self::assertSame(4, (int)$role['data_scope'], '默认「仅本人」，放开权限必须写成用例里可见的一行');
        self::assertSame(1, (int)$role['status']);
    }

    public function test_make_does_not_touch_the_database(): void
    {
        $before = (int)Db::name('user')->count();
        /** @var array<string,mixed> $draft */
        $draft = UserFactory::make();

        self::assertArrayNotHasKey('id', $draft);
        self::assertSame($before, (int)Db::name('user')->count());
    }
}
