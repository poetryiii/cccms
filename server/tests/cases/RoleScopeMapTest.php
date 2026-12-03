<?php

declare(strict_types=1);

use plugin\cccms\support\DataScope;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/**
 * 角色档位按模块覆盖（`sys_role.data_scope_map`）。
 *
 * 背景：`data_scope` 是单值，表达不了「模块 A 看全部、模块 B 只看本人」这类组合；
 * 多角色时档位取最宽松值，加一个全局只读角色会顺带放大所有模块。
 * 详见 docs/审查结果汇总_2026-11-12.md §2.8。
 *
 * 匹配顺序必须锁死：精确表名 → 最长前缀 → `default` → `data_scope`。
 * 顺序错一位的后果是「以为收窄了、其实放开了」，比不配更危险。
 */
return static function (): void {
    suite('角色按模块档位');

    test('decodeScopeMap 丢弃非法键与非法档位（手工 SQL / 旧数据兜底）', function (): void {
        same(
            ['biz_*' => 1, 'file' => 4, 'default' => 3],
            DataScope::decodeScopeMap('{"biz_*":1,"file":4,"default":3}'),
            '合法配置应原样解析（数组里也要能接受 JSON 字符串）'
        );

        same([], DataScope::decodeScopeMap('{"bad-key":3,"file":9,"*":1}'), '非法键 / 非法档位 / 裸 * 一律丢弃');
        same(['upper' => 2], DataScope::decodeScopeMap(['UPPER' => '2']), '键统一小写：表名大小写不敏感');
        same([], DataScope::decodeScopeMap(null), '空值 = 不覆盖');
        same([], DataScope::decodeScopeMap('not json'), '非 JSON 不应抛异常，视为未配置');
    });

    test('匹配顺序：精确表名 → 最长前缀 → default → 角色档位', function (): void {
        $plan = [
            'roleScope'   => 4,
            'tableScopes' => ['default' => 3, 'biz_*' => 2, 'biz_account_main' => 1, 'biz_account*' => 5],
        ];

        same(1, DataScope::scopeForTable($plan, 'biz_account_main'), '精确表名优先于任何前缀');
        same(5, DataScope::scopeForTable($plan, 'biz_account_time'), '最长前缀优先于更短的前缀');
        same(2, DataScope::scopeForTable($plan, 'biz_ad'), '命中 `biz_*`');
        same(3, DataScope::scopeForTable($plan, 'user'), '都没命中时落到 default');
        same(4, DataScope::scopeForTable(['roleScope' => 4, 'tableScopes' => []], 'user'), '未配置覆盖 = 完全沿用原档位');
        same(1, DataScope::scopeForTable($plan, 'app.biz_account_main'), '带库前缀的表名按末段匹配');
    });

    test('覆盖只作用于指定表：file 用「全部」，其它表仍是「仅本人」', function (): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');

        $roleId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__scopemap_' . $suffix,
            'code' => '__itest__scopemap_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1,
            'data_scope' => 4,
            'data_scope_map' => '{"file":1}',
            'create_time' => $now, 'update_time' => $now,
        ]);
        $userId = (int)Db::name('user')->insertGetId([
            'username' => '__itest__scopemap_' . $suffix,
            'password' => password_hash('test123', PASSWORD_BCRYPT),
            'nickname' => 'scope map test', 'status' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);

        try {
            Db::name('user_role')->insert(['user_id' => $userId, 'role_id' => $roleId]);
            $user = new UserContext($userId, 'scopemap', superAdmin: false, permissions: []);

            $fileQuery = Db::name('file');
            DataScope::row($fileQuery, $user, ['table' => 'file']);
            $fileSql = $fileQuery->buildSql(false);
            ok(!str_contains($fileSql, 'create_by'), 'file 配了「全部数据」就不应再叠加「仅本人」基线');

            $userQuery = Db::name('user');
            DataScope::row($userQuery, $user, ['owner' => 'id', 'table' => 'user']);
            contains('id', $userQuery->buildSql(false), '未覆盖的表仍按原档位收紧');
        } finally {
            Db::name('user_role')->where('user_id', $userId)->delete();
            Db::name('user')->where('id', $userId)->delete();
            Db::name('role')->where('id', $roleId)->delete();
        }
    }, true);

    test('多角色合并：同一模块取最宽松值，与 data_scope 的 min() 同口径', function (): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');

        $roleA = (int)Db::name('role')->insertGetId([
            'name' => '__itest__scopemap_a_' . $suffix, 'code' => '__itest__scopemap_a_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1,
            'data_scope' => 4, 'data_scope_map' => '{"file":1}',
            'create_time' => $now, 'update_time' => $now,
        ]);
        $roleB = (int)Db::name('role')->insertGetId([
            'name' => '__itest__scopemap_b_' . $suffix, 'code' => '__itest__scopemap_b_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1,
            'data_scope' => 4, 'data_scope_map' => '{"file":3}',
            'create_time' => $now, 'update_time' => $now,
        ]);
        $userId = (int)Db::name('user')->insertGetId([
            'username' => '__itest__scopemap_m_' . $suffix,
            'password' => password_hash('test123', PASSWORD_BCRYPT),
            'nickname' => 'scope map merge', 'status' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);

        try {
            Db::name('user_role')->insertAll([
                ['user_id' => $userId, 'role_id' => $roleA],
                ['user_id' => $userId, 'role_id' => $roleB],
            ]);
            $user = new UserContext($userId, 'scopemap', superAdmin: false, permissions: []);

            // 两个角色分别配 1 与 3：合并后应按最宽松的 1 走（不加基线）
            $query = Db::name('file');
            DataScope::row($query, $user, ['table' => 'file']);
            $sql = $query->buildSql(false);
            ok(!str_contains($sql, '1 = 0'), '最宽松档位是 1，不应 fail-closed');
            ok(!str_contains($sql, 'create_by') && !str_contains($sql, 'dept_id'), '合并后应按档位 1 跳过基线');
        } finally {
            Db::name('user_role')->where('user_id', $userId)->delete();
            Db::name('user')->where('id', $userId)->delete();
            Db::name('role')->whereIn('id', [$roleA, $roleB])->delete();
        }
    }, true);
};
