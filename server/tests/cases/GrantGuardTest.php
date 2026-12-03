<?php

declare(strict_types=1);

use plugin\cccms\support\ApiException;
use plugin\cccms\support\DataScope;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\GrantGuard;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/**
 * 授权力上限（P0-1 / P0-2）回归。
 *
 * 覆盖的是「有角色/用户管理节点的人能不能把自己提成超管」这条链路：
 * 四条必须被挡住的越权路径 + 超管直通 + 合法路径不被误伤。
 *
 * 需要数据库（角色、用户、role_node 都要落行才能判定），不可用时自动跳过。
 */
return static function (): void {
    suite('授权力上限（GrantGuard）');

    /**
     * 断言调用抛的是「无权限」，而不是 500 / 参数错误。
     * 用返回值代替 expectException：运行器是零依赖的，没有 PHPUnit 的断言器。
     */
    $denied = static function (callable $fn, string $message): void {
        try {
            $fn();
        } catch (ApiException $e) {
            same(ErrorCode::NO_PERMISSION, $e->getCode(), $message . '（错误码应为 NO_PERMISSION）');
            return;
        }
        fail($message . '：本应被拒绝，却放行了');
    };

    $allowed = static function (callable $fn, string $message): void {
        try {
            $fn();
        } catch (Throwable $e) {
            fail($message . '：本应放行，却抛了 ' . $e::class . '：' . $e->getMessage());
        }
    };

    test('超管直通：节点 / 档位 / 角色分配都不被护栏挡住', static function () use ($allowed): void {
        $super = new UserContext(1, 'root', superAdmin: true, permissions: []);
        $allowed(static fn () => GrantGuard::assertNodes($super, ['cccms:backup:download']), '超管授予平台级节点');
        $allowed(static fn () => GrantGuard::assertScope($super, 1), '超管授予全部数据档');
        $allowed(static fn () => GrantGuard::assertRoleAssignable($super, [999999]), '超管分配任意角色');
        same(1, DataScope::effectiveScope($super), '超管的有效档位应为 1（全部数据）');
    });

    test('节点：只能授予自己已拥有的 slug，平台级节点一律不许转授', static function () use ($denied, $allowed): void {
        $op = new UserContext(2, 'ops', superAdmin: false, permissions: ['cccms:role:index', 'cccms:user:index']);

        $allowed(static fn () => GrantGuard::assertNodes($op, ['cccms:role:index']), '授予自己拥有的节点');
        $denied(static fn () => GrantGuard::assertNodes($op, ['cccms:role:delete']), '授予自己未拥有的节点');
        // 即便碰巧持有平台级节点，也不能再授出去
        $withPlatform = new UserContext(2, 'ops', superAdmin: false, permissions: ['cccms:backup:download']);
        $denied(static fn () => GrantGuard::assertNodes($withPlatform, ['cccms:backup:download']), '转授平台级节点');
    });

    test('档位：非超管只能授予不宽于自身的档位', static function () use ($denied, $allowed): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');
        $roleId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__guard_' . $suffix,
            'code' => '__itest__guard_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1,
            // 该角色本身是「仅本人」，操作者的 effectiveScope 因此为 4
            'data_scope' => 4,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $userId = (int)Db::name('user')->insertGetId([
            'username' => '__itest__guard_' . $suffix,
            'password' => password_hash('test123', PASSWORD_BCRYPT),
            'nickname' => 'guard test', 'status' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);

        try {
            Db::name('user_role')->insert(['user_id' => $userId, 'role_id' => $roleId]);
            $op = new UserContext($userId, 'ops', superAdmin: false, permissions: ['cccms:role:index']);

            same(4, DataScope::effectiveScope($op), '前置条件：操作者档位应为 4');
            $denied(static fn () => GrantGuard::assertScope($op, 1), '授予「全部数据」');
            $denied(static fn () => GrantGuard::assertScope($op, 2), '授予「本部门及以下」');
            $allowed(static fn () => GrantGuard::assertScope($op, 4), '授予同级档位');
            $allowed(static fn () => GrantGuard::assertScope($op, 5), '授予自定义档（无基线，只会收窄）');
        } finally {
            Db::name('user_role')->where('user_id', $userId)->delete();
            Db::name('user')->where('id', $userId)->delete();
            Db::name('role')->where('id', $roleId)->delete();
        }
    }, true);

    test('角色：不能分配 super_admin，也不能分配权限高于自身的角色', static function () use ($denied, $allowed): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');

        $mk = static function (string $code, array $nodes) use ($suffix, $now): int {
            $id = (int)Db::name('role')->insertGetId([
                'name' => '__itest__guard_' . $code . '_' . $suffix,
                'code' => '__itest__guard_' . $code . '_' . $suffix,
                'parent_id' => 0, 'sort' => 0, 'status' => 1, 'data_scope' => 4,
                'create_time' => $now, 'update_time' => $now,
            ]);
            foreach ($nodes as $node) {
                Db::name('role_node')->insert(['role_id' => $id, 'node' => $node]);
            }
            return $id;
        };

        $highId = $mk('high', ['cccms:user:delete']);
        $lowId  = $mk('low', ['cccms:role:index']);

        // `code = super_admin` 是全局唯一索引：库里已有真超管角色就复用（且绝不能删），
        // 没有才临时造一个，清理时只删自己造的那条
        $superId  = (int)(Db::name('role')->where('code', 'super_admin')->value('id') ?? 0);
        $ownsSuper = $superId === 0;
        if ($ownsSuper) {
            $superId = $mk('super', []);
            Db::name('role')->where('id', $superId)->update(['code' => 'super_admin']);
        }

        try {
            $op = new UserContext(3, 'ops', superAdmin: false, permissions: ['cccms:role:index', 'cccms:user:index']);

            $denied(static fn () => GrantGuard::assertRoleAssignable($op, [$superId]), '分配 super_admin 角色');
            $denied(static fn () => GrantGuard::assertRoleAssignable($op, [$highId]), '分配含额外节点的角色');
            $allowed(static fn () => GrantGuard::assertRoleAssignable($op, [$lowId]), '分配节点 ⊆ 自身的角色');
        } finally {
            $owned = $ownsSuper ? [$superId, $highId, $lowId] : [$highId, $lowId];
            Db::name('role_node')->whereIn('role_id', $owned)->delete();
            Db::name('role')->whereIn('id', $owned)->delete();
        }
    }, true);

    test('子角色继承来的高权限节点同样要挡住', static function () use ($denied): void {
        $suffix = bin2hex(random_bytes(4));
        $now    = date('Y-m-d H:i:s');

        $parentId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__guard_parent_' . $suffix,
            'code' => '__itest__guard_parent_' . $suffix,
            'parent_id' => 0, 'sort' => 0, 'status' => 1, 'data_scope' => 4,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $childId = (int)Db::name('role')->insertGetId([
            'name' => '__itest__guard_child_' . $suffix,
            'code' => '__itest__guard_child_' . $suffix,
            'parent_id' => $parentId, 'sort' => 0, 'status' => 1, 'data_scope' => 4,
            'create_time' => $now, 'update_time' => $now,
        ]);

        try {
            // 子节点本身没有特权，特权全部来自父角色
            Db::name('role_node')->insert(['role_id' => $parentId, 'node' => 'cccms:terminal:run']);
            $op = new UserContext(4, 'ops', superAdmin: false, permissions: ['cccms:role:index']);
            $denied(static fn () => GrantGuard::assertRoleAssignable($op, [$childId]), '分配继承了高权限父角色的子角色');
        } finally {
            Db::name('role_node')->whereIn('role_id', [$parentId, $childId])->delete();
            Db::name('role')->whereIn('id', [$parentId, $childId])->delete();
        }
    }, true);
};
