<?php

declare(strict_types=1);

use Cccms\Test\Fixture;
use think\facade\Db;

/**
 * 测试夹具工厂（tests/support/Fixture.php）的自测。
 *
 * 夹具本身出错会让**所有**集成用例的清理同时失效（脏数据越积越多，最后表现为
 * 「一堆用例随机失败」），所以它必须自己有回归保护：
 *   - 标记必须带随机串（跑两次、并行跑都不冲突）；
 *   - 清理必须按主键删干净，临时表必须 DROP；
 *   - **析构兜底**要真的生效 —— 断言失败时用例不会走到 `cleanup()`。
 */
return static function (): void {
    suite('测试夹具工厂（Fixture）');

    test('标记隔离：同一 tag 两次 make 也不同，且带 __itest__ 前缀', function (): void {
        $a = Fixture::make('demo');
        $b = Fixture::make('demo');

        ok($a->marker() !== $b->marker(), '两次 make 必须不同（否则并行/重跑会互相删数据）');
        ok(str_starts_with($a->marker(), '__itest__demo__'), '标记要能一眼认出是测试写的');

        $a->cleanup();
        $b->cleanup();
    });

    test('插入 / 清理：按主键删干净，临时表也一并 DROP', function (): void {
        $fx = Fixture::make('demo');
        $full = $fx->table(
            'itest_fixture',
            '`id` bigint unsigned NOT NULL AUTO_INCREMENT, `name` varchar(64) NOT NULL, PRIMARY KEY (`id`)'
        );

        $id = $fx->insert('itest_fixture', $fx->stamp(['name' => '待删'], 'name'));
        ok($id > 0, 'insert 应返回自增主键');
        same($fx->marker(), (string)Db::name('itest_fixture')->where('id', $id)->value('name'), 'stamp 应把标记写进指定列');

        $fx->cleanup();

        same([], Db::query("SHOW TABLES LIKE '{$full}'"), '临时表应被 DROP');
    }, true);

    test('析构兜底：作用域结束即清理，不依赖 try/finally', function (): void {
        // 外层夹具负责建表（它的生命周期覆盖整条用例），内层夹具只插一行后立即离开作用域
        $outer = Fixture::make('outer');
        $outer->table(
            'itest_fixture',
            '`id` bigint unsigned NOT NULL AUTO_INCREMENT, `name` varchar(64) NOT NULL, PRIMARY KEY (`id`)'
        );

        $id = (static function (): int {
            $inner = Fixture::make('inner');

            return $inner->insert('itest_fixture', ['name' => '析构后应消失']);
        })();

        same(
            0,
            (int)Db::name('itest_fixture')->where('id', $id)->count(),
            '用例闭包/局部作用域结束后应自动删除（断言失败时同样生效）'
        );

        $outer->cleanup();
    }, true);

    test('purge 兜底：没有独立主键的关联表也能按列值清理', function (): void {
        $fx = Fixture::make('purge');
        // 关联表没有业务主键，但 ORM 的写入路径需要一个自增 id 才稳（测试表不心疼）；
        // 表名与前面的用例错开：同名表的列结构会被 ORM 缓存，复用会报「fields not exists」
        $full = $fx->table(
            'itest_fixture_rel',
            '`id` bigint unsigned NOT NULL AUTO_INCREMENT,'
            . ' `role_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, PRIMARY KEY (`id`)'
        );

        Db::name('itest_fixture_rel')->insert(['role_id' => 7, 'user_id' => 9]);
        $fx->purge('itest_fixture_rel', 'role_id', '7');

        // purge 只是登记，真正删除发生在 cleanup（这里先确认登记不改变数据）
        same(1, (int)Db::name('itest_fixture_rel')->where('role_id', 7)->count(), 'purge 不应立即删数据');

        $fx->cleanup();

        same([], Db::query("SHOW TABLES LIKE '{$full}'"), '临时表已随清理 DROP');
    }, true);
};
