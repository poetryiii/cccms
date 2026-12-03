<?php

declare(strict_types=1);

use plugin\cccms\app\logic\MenuLogic;
use plugin\cccms\support\UserContext;

/**
 * 平台级菜单只对超管可见。
 *
 * `MenuLogic::userTree()` 会用 `PlatformNodes::isPlatformOnly()` 把平台级节点
 * （备份 / 升级 / 终端 / 生成器 / 运维 / 监控）从非超管的菜单树里摘掉：
 * 前端据此不注册动态路由，避免「菜单里点进去必然 403」。
 *
 * 需要真实 MySQL（`sys_menu` 已由 menu-sync 写入 `cccms:backup` 等节点）。
 */
return static function (): void {
    suite('平台级菜单的可见性');

    /** 递归收集菜单树里所有 node slug（含按钮） */
    $collectNodes = static function (array $nodes) use (&$collectNodes): array {
        $out = [];
        foreach ($nodes as $node) {
            $slug = (string)($node['node'] ?? '');
            if ($slug !== '') {
                $out[] = $slug;
            }
            if (!empty($node['children']) && is_array($node['children'])) {
                $out = array_merge($out, $collectNodes($node['children']));
            }
        }

        return $out;
    };

    test('超管能看到平台级菜单（数据备份）', function () use ($collectNodes): void {
        $tree  = MenuLogic::userTree(new UserContext(1, 'admin', superAdmin: true));
        $nodes = $collectNodes($tree);

        ok(in_array('cccms:backup', $nodes, true), '超管应含「数据备份」菜单');
    }, true);

    test('非超管看不到平台级菜单，普通业务菜单保留', function () use ($collectNodes): void {
        $tree  = MenuLogic::userTree(new UserContext(2, 'ops', superAdmin: false, permissions: ['cccms:backup']));
        $nodes = $collectNodes($tree);

        ok(!in_array('cccms:backup', $nodes, true), '非超管即使有权限码也不应看到「数据备份」');
        ok(in_array('cccms:user', $nodes, true), '非平台级菜单（用户管理）应保留');
    }, true);
};
