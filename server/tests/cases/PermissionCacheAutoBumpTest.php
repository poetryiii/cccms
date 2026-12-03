<?php

declare(strict_types=1);

use plugin\cccms\app\model\Role;
use plugin\cccms\app\model\User;
use plugin\cccms\app\model\UserRole;
use plugin\cccms\support\PermissionCache;
use think\facade\Db;

/**
 * 权限缓存的"写后自动失效"。
 *
 * 覆盖的是机制本身，而不是某个业务方法：
 *   - 关系表（user_role）的 insertAll / delete 必须让版本号 +1；
 *   - 角色（role）的构造器 update 必须让版本号 +1；
 *   - 用户行写入（登录会更新 login_time）**不能**让版本号 +1 —— 否则每次登录
 *     都会把全站权限缓存清空一遍，这正是"给每张表都打开自动失效"的典型事故。
 *
 * 需要数据库 + Redis；不可用时自动跳过（见 tests/run.php）。
 */
return static function (): void {
    suite('权限缓存自动失效');

    test('关系表 / 角色的写入自动 bump，用户行写入不 bump', static function (): void {
        if (!PermissionCache::enabled()) {
            skipTest('Redis 不可用，无法读取权限缓存版本号');
        }

        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');

        $roleId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__cache_' . $suffix,
            'code' => '__itest__cache_' . $suffix,
            'parent_id' => 0,
            'sort' => 0,
            'status' => 1,
            'remark' => 'permission cache test',
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $userId = (int)Db::name('user')->insertGetId([
            'username' => '__itest__cache_' . $suffix,
            'password' => password_hash('test123', PASSWORD_BCRYPT),
            'nickname' => 'cache test',
            'status' => 1,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        try {
            $v0 = PermissionCache::version();

            // 1. 关系表插入：权限集合变了，必须失效
            UserRole::insertAll([['user_id' => $userId, 'role_id' => $roleId]]);
            same($v0 + 1, PermissionCache::version(), 'user_role 插入后版本号应 +1');

            // 2. 角色改动：角色名 / 状态会进缓存上下文，必须失效
            Role::where('id', $roleId)->update(['remark' => 'changed by test']);
            same($v0 + 2, PermissionCache::version(), 'role 更新后版本号应 +1');

            // 3. 用户行改动（登录场景）：不在缓存上下文里，不能失效
            User::where('id', $userId)->update(['login_time' => $now]);
            same($v0 + 2, PermissionCache::version(), 'user 行更新不应作废权限缓存（否则每次登录全站击穿）');

            // 4. 关系表删除：解除角色同样必须失效
            UserRole::where('user_id', $userId)->delete();
            same($v0 + 3, PermissionCache::version(), 'user_role 删除后版本号应 +1');
        } finally {
            Db::name('user_role')->where('user_id', $userId)->delete();
            Db::name('user')->where('id', $userId)->delete();
            Db::name('role')->where('id', $roleId)->delete();
        }
    }, true);
};
