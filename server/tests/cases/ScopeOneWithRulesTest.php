<?php

declare(strict_types=1);

use plugin\cccms\support\DataScope;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/**
 * P1-2 回归：档位 1（全部数据）不再吞掉自定义行级规则。
 *
 * 修之前 `DataScopeRowTrait::row()` 里有一句 `if ($scope === 1) return;`，
 * 结果是「组长看全部数据，但只准看自己带的 5 个账户」这类组合根本配不出来：
 * 配 1 → 规则被忽略；配 5 → 每条表都得写规则，漏一条就 fail-closed。
 *
 * 需要数据库：规则与角色都要落行，`DataScope::plan()` 会读它们。
 */
return static function (): void {
    suite('全部数据档叠加自定义规则');

    test('scope=1 时不加基线，但自定义 row 规则仍然生效', static function (): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');

        $roleId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__scope1_' . $suffix,
            'code' => '__itest__scope1_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1, 'data_scope' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $userId = (int)Db::name('user')->insertGetId([
            'username' => '__itest__scope1_' . $suffix,
            'password' => password_hash('test123', PASSWORD_BCRYPT),
            'nickname' => 'scope1 test', 'status' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $ruleId = 0;

        try {
            Db::name('user_role')->insert(['user_id' => $userId, 'role_id' => $roleId]);
            // `file` 是 seed 里已登记的受控表，绑定表的规则才会命中（见 DataScopeLookupTrait::rules）
            $ruleId = (int)Db::name('data_rule')->insertGetId([
                'name'       => '__itest__scope1_' . $suffix,
                'role_id'    => $roleId,
                'bind_mode'  => 'or',
                'table_name' => 'file',
                'field'      => 'id',
                'action'     => 'row',
                'operator'   => 'in',
                'value'      => '11,22',
                'value_type' => 'static',
                'create_time' => $now, 'update_time' => $now,
            ]);

            $user  = new UserContext($userId, 'scope1', superAdmin: false, permissions: []);
            $query = Db::name('file');
            DataScope::row($query, $user, ['owner' => 'create_by', 'table' => 'file']);
            $sql = $query->buildSql(false);

            ok(!str_contains($sql, 'create_by') && !str_contains($sql, 'dept_id'), '全部数据档仍不应叠加基线 where');
            contains('11', $sql, 'scope=1 下自定义规则仍应拼进 SQL');
            contains('22', $sql, 'in 列表的两个值都应出现');

            // 超管仍然完全旁路（不能被规则误伤）
            $superQuery = Db::name('file');
            DataScope::row($superQuery, new UserContext(1, 'root', superAdmin: true), ['table' => 'file']);
            $superSql = $superQuery->buildSql(false);
            ok(!str_contains($superSql, '11') && !str_contains($superSql, 'create_by'), '超管应完全旁路');
        } finally {
            if ($ruleId > 0) {
                Db::name('data_rule')->where('id', $ruleId)->delete();
            }
            Db::name('user_role')->where('user_id', $userId)->delete();
            Db::name('user')->where('id', $userId)->delete();
            Db::name('role')->where('id', $roleId)->delete();
        }
    }, true);
};
