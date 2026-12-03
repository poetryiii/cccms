<?php

declare(strict_types=1);

use plugin\cccms\app\logic\MenuLogic;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use think\facade\Db;

/**
 * 菜单权限标识（slug）的服务端校验。
 *
 * `sys_menu.node` 上有 `uk_node` 唯一键，而唯一键是**表级**的 —— 回收站里的节点同样占位。
 * 之前 create/update 直接把输入写库：空标识或重复标识会以 1062 的形式变成 500，
 * 用户看到的只有「服务器错误」，根本不知道是标识重了。
 *
 * 这里钉住四件事：
 *   1. 空标识 → 422（不是 500）；
 *   2. 非法字符 → 422；
 *   3. 与**活跃**节点重复 → 422；
 *   4. 与**回收站**里的节点重复 → 同样是 422（查重必须绕开软删作用域）；
 *   5. 更新自己时不算重复（否则改标题都保存不了）。
 */
return static function (): void {
    suite('菜单：权限标识的服务端校验');

    $prefix = 'itest_node_' . bin2hex(random_bytes(3));

    $cleanup = static function () use ($prefix): void {
        // 原生查询：要连软删的行一起清掉，不能走 SoftDelete 作用域
        Db::name('menu')->where('node', 'like', $prefix . '%')->delete();
    };

    /** 直接插一行（绕开 MenuLogic，避免被校验逻辑本身挡住） */
    $insertNode = static function (string $node, ?string $deleteTime = null): int {
        return (int)Db::name('menu')->insertGetId([
            'parent_id'   => 0,
            'type'        => 3,
            'title'       => 'itest ' . $node,
            'path'        => '',
            'component'   => '',
            'icon'        => '',
            'sort'        => 0,
            'node'        => $node,
            'status'      => 1,
            'keep_alive'  => 0,
            'remark'      => '',
            'create_time' => date('Y-m-d H:i:s'),
            'delete_time' => $deleteTime,
        ]);
    };

    $expect422 = static function (callable $fn, string $label): void {
        try {
            $fn();
            fail($label . '：应抛 422，但没有抛异常');
        } catch (ApiException $e) {
            same(ErrorCode::PARAM_INVALID, $e->getCode(), $label . '：应返回 422 而不是 500');
        }
    };

    test('空标识 / 非法字符直接 422，不会落到数据库唯一键', function () use ($expect422): void {
        requireTable('sys_menu');

        $expect422(
            static fn () => MenuLogic::create(['type' => 3, 'title' => '空标识', 'node' => '   ']),
            '空标识'
        );
        $expect422(
            static fn () => MenuLogic::create(['type' => 3, 'title' => '带空格', 'node' => 'bad node!']),
            '非法字符'
        );
    }, true);

    test('与活跃节点重复 → 422', function () use ($prefix, $cleanup, $insertNode, $expect422): void {
        requireTable('sys_menu');
        $cleanup();

        try {
            $node = $prefix . '_dup';
            $insertNode($node);

            $expect422(
                static fn () => MenuLogic::create(['type' => 3, 'title' => '重复', 'node' => $node]),
                '活跃节点重复'
            );
        } finally {
            $cleanup();
        }
    }, true);

    test('与回收站里的节点重复 → 同样 422（唯一键是表级的）', function () use ($prefix, $cleanup, $insertNode, $expect422): void {
        requireTable('sys_menu');
        $cleanup();

        try {
            $node = $prefix . '_trashed';
            $insertNode($node, date('Y-m-d H:i:s'));

            $expect422(
                static fn () => MenuLogic::create(['type' => 3, 'title' => '撞回收站', 'node' => $node]),
                '回收站节点重复'
            );
        } finally {
            $cleanup();
        }
    }, true);

    test('更新时排除自己：改标题不会因为「标识重复」失败', function () use ($prefix, $cleanup, $insertNode): void {
        requireTable('sys_menu');
        $cleanup();

        try {
            $node = $prefix . '_self';
            $id   = $insertNode($node);

            MenuLogic::update($id, ['node' => $node, 'title' => '改名后的标题']);

            same('改名后的标题', (string)Db::name('menu')->where('id', $id)->value('title'));
        } finally {
            $cleanup();
        }
    }, true);
};
