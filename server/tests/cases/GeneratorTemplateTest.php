<?php

declare(strict_types=1);

use plugin\cccms\app\logic\GeneratorLogic;

/**
 * 代码生成器模板的「现状对齐」回归。
 *
 * 生成器是最典型的「错一次，错一片」：模板里写错一个组件库，后面生成的每个模块都错，
 * 而且错误要等到有人把页面点开才暴露。所以四个曾经漂移的点各钉一条用例：
 *   - UI 库必须是 Element Plus（不是 Arco）；
 *   - controller 的写入口必须带 `fields:` 白名单（否则产物过不了 write-guard-check）；
 *   - api 封装必须落在平铺约定 `api/{module}.ts` / `api/{plugin}/{module}.ts`；
 *   - 必须同时产出 `db/migrations/*_create_*.sql`。
 *
 * 用例不连库：模板方法本身是纯函数，直接构造上下文调用即可。
 */
return static function (): void {
    suite('代码生成器模板');

    $ctx = [
        'plugin'      => 'demo',
        'table'       => 'demo_item',
        'tableFull'   => 'sys_demo_item',
        'module'      => 'item',
        'Module'      => 'Item',
        'ModuleLogic' => 'ItemLogic',
        'title'       => '示例',
        'pk'          => 'id',
        'menuSlug'    => 'demo:item',
        'path'        => '/demo/item',
        'component'   => 'demo/item/index',
        'apiPath'     => 'frontend/src/api/demo/item.ts',
        'apiImport'   => '@/api/demo/item',
        'migration'   => '20260101000000_create_item.sql',
        'fields'      => [],
        'columns'     => [
            ['name' => 'id', 'type' => 'bigint', 'full' => 'bigint unsigned', 'nullable' => false, 'default' => null, 'extra' => 'auto_increment', 'comment' => 'ID', 'primary' => true],
            ['name' => 'name', 'type' => 'varchar', 'full' => 'varchar(64)', 'nullable' => false, 'default' => '', 'extra' => '', 'comment' => '名称', 'primary' => false],
            ['name' => 'status', 'type' => 'tinyint', 'full' => 'tinyint', 'nullable' => false, 'default' => '1', 'extra' => '', 'comment' => '状态', 'primary' => false],
            ['name' => 'remark', 'type' => 'text', 'full' => 'text', 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => '备注', 'primary' => false],
            ['name' => 'create_time', 'type' => 'datetime', 'full' => 'datetime', 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => '创建时间', 'primary' => false],
        ],
    ];
    $ctx['fields'] = array_values(array_filter(
        $ctx['columns'],
        static fn (array $c): bool => !in_array($c['name'], ['id', 'create_time', 'update_time', 'delete_time'], true)
    ));

    /** 调私有模板方法（模板是纯函数，不需要起框架） */
    $tpl = static function (string $method, array $ctx): string {
        $ref = new ReflectionMethod(GeneratorLogic::class, $method);
        $ref->setAccessible(true);

        return (string)$ref->invoke(null, $ctx);
    };

    /** @return list<array{path:string,content:string}> */
    $filesOf = static function (array $ctx): array {
        $ref = new ReflectionMethod(GeneratorLogic::class, 'files');
        $ref->setAccessible(true);

        /** @var list<array{path:string,content:string}> $files */
        $files = $ref->invoke(null, $ctx);

        return $files;
    };

    /** 产物路径列表拼成字符串，便于 `contains` 断言 */
    $pathsOf = static fn (array $files): string => implode("\n", array_column($files, 'path'));

    test('页面模板用 Element Plus，不再出现 Arco 组件', function () use ($tpl, $ctx): void {
        $vue = $tpl('tplVue', $ctx);

        contains("from 'element-plus'", $vue, '必须从 element-plus 引入 Message / MessageBox');
        contains('<el-table', $vue, '表格必须是 Element Plus 组件');
        contains('<el-pagination', $vue, '分页必须是 Element Plus 组件');
        ok(!str_contains($vue, 'arco'), '不得出现 @arco-design 依赖');
        ok(!str_contains($vue, '<a-table'), '不得出现 Arco 的 a-table');
        contains('defineOptions({ name: \'demo:item\' })', $vue, 'defineOptions.name 必须等于菜单 slug（keep-alive 命中缓存）');
    });

    test('写入口声明 fields 白名单（拒绝 Mass Assignment）', function () use ($tpl, $ctx): void {
        $controller = $tpl('tplController', $ctx);

        ok(!preg_match('/#\[Restrict\(methods: \[\'PUT\'\]\)\]/', $controller), '不允许出现不带 fields 的 Restrict');
        contains("#[Restrict(methods: ['POST'], fields: ['name', 'status', 'remark'])]", $controller);
        contains("#[Restrict(methods: ['PUT'], fields: ['name', 'status', 'remark'])]", $controller);
        contains("#[Restrict(methods: ['DELETE'], fields: ['id'])]", $controller, '删除只接受主键');
    });

    test('api 封装走平铺路径，且引用路径与产物一致', function () use ($tpl, $ctx, $filesOf, $pathsOf): void {
        $paths = $pathsOf($filesOf($ctx));
        ok(!str_contains($paths, 'api/auto/'), 'api/auto 目录约定已废弃');
        contains('frontend/src/api/demo/item.ts', $paths, 'api 应落在 api/{plugin}/{module}.ts');

        $vue = $tpl('tplVue', $ctx);
        contains("from '@/api/demo/item'", $vue, '页面 import 必须指向同一份文件');
    });

    test('同时产出建表迁移（-- @up / -- @down）', function () use ($tpl, $ctx, $filesOf, $pathsOf): void {
        contains('db/migrations/20260101000000_create_item.sql', $pathsOf($filesOf($ctx)), '缺少迁移文件');

        $sql = $tpl('tplMigration', $ctx);
        contains('-- @up', $sql);
        contains('-- @down', $sql);
        contains('CREATE TABLE IF NOT EXISTS `sys_demo_item`', $sql);
        contains('AUTO_INCREMENT', $sql, '主键自增属性必须保留');
        contains("COMMENT '名称'", $sql, '列注释必须保留');
        contains('DROP TABLE IF EXISTS `sys_demo_item`', $sql);
    });
};
