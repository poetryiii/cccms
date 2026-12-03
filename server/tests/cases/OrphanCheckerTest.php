<?php

declare(strict_types=1);

use plugin\cccms\support\OrphanChecker;
use think\facade\Db;

/**
 * 孤儿行扫描（§3.3）回归。
 *
 * 全库没有外键，关联表完整性靠应用层补丁；这个检查器的价值全在「真的查了」：
 *   - 清单写错（表名 / 列名不存在）→ 查库抛异常 → 被 catch 吞掉 → 永远"通过"；
 *   - 检测逻辑写错（JOIN 条件反了 / whereNull 漏了）→ 有孤儿也报不出来。
 * 因此两条都要锁：清单必须指向真实表列，构造一条孤儿必须被抓到。
 *
 * 需要数据库；不可用时自动跳过。
 */
return static function (): void {
    suite('孤儿行扫描（§3.3）');

    test('关系清单必须指向真实存在的表与列', static function (): void {
        $relations = OrphanChecker::relations();
        ok($relations !== [], '关系清单为空：扫描等于没做');

        foreach ($relations as [$child, $childCol, $parent, $parentCol]) {
            foreach ([[$child, $childCol], [$parent, $parentCol]] as [$table, $column]) {
                try {
                    Db::table($table)->limit(1)->column($column);
                } catch (Throwable $e) {
                    fail("关系清单指向不存在的 {$table}.{$column}：{$e->getMessage()}");
                }
            }
        }
    }, true);

    test('构造一条孤儿行必须被扫出来，清理后不再报', static function (): void {
        $missing = 99999998; // 不存在的 user / role

        Db::name('user_role')->insert(['user_id' => $missing, 'role_id' => $missing]);
        $id = (int)Db::name('user_role')
            ->where('user_id', $missing)
            ->where('role_id', $missing)
            ->value('id');

        try {
            $messages = array_map(
                static fn (array $f): string => (string)$f['msg'],
                OrphanChecker::check()
            );
            $joined = implode("\n", $messages);

            contains('sys_user_role.user_id', $joined, '指向不存在用户的授权行没被扫出来');
            contains('sys_user_role.role_id', $joined, '指向不存在角色的授权行没被扫出来');

            foreach (OrphanChecker::check() as $finding) {
                same('warn', $finding['level'], '孤儿行是存量数据问题，应报 warn 而不是 error（否则门禁会被无视）');
            }
        } finally {
            Db::name('user_role')->where('id', $id)->delete();
        }

        foreach (OrphanChecker::check() as $finding) {
            ok(
                !str_contains((string)$finding['msg'], (string)$missing),
                '清理后不该再报这条孤儿行：' . $finding['msg']
            );
        }
    }, true);
};
