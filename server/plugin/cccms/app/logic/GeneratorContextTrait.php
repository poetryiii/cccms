<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\app\model\Menu;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use think\facade\Db;

/**
 * 代码生成器：上下文推导与落盘（表结构 → 字段 / 数据权限片段 / 菜单注册）。
 *
 * 上下文只从这里产出，模板层只读不猜：模板里出现「读表结构」的代码，
 * 就意味着同一份推导散落在十几个模板里，改一次口径要改十几处。
 *
 * 由 `GeneratorLogic` 组合。
 */
trait GeneratorContextTrait
{
    /**
     * 上下文推导：module / Module / slug / path / component。
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private static function context(array $config): array
    {
        $plugin = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($config['plugin'] ?? 'cccms'))) ?: 'cccms';
        $table  = strtolower(trim((string)($config['table'] ?? '')));
        if ($table === '') {
            throw new ApiException(I18n::t('generator.table_required'), ErrorCode::PARAM_INVALID);
        }

        // 去掉连接配置里的 sys_ 前缀，作为模型表名
        $prefix = (string)config('plugin.cccms.database.connections.mysql.prefix', 'sys_');
        $bare = ($prefix !== '' && str_starts_with($table, $prefix)) ? substr($table, strlen($prefix)) : $table;

        $module = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($config['module'] ?? $bare))) ?: $bare;
        if ($module === '') {
            throw new ApiException(I18n::t('generator.module_required'), ErrorCode::PARAM_INVALID);
        }

        $columns = self::columns($table);
        if (!$columns) {
            throw new ApiException(I18n::t('generator.table_not_found', ['table' => $table]), ErrorCode::PARAM_INVALID);
        }
        $pk = 'id';
        foreach ($columns as $c) {
            if ($c['primary']) {
                $pk = $c['name'];
                break;
            }
        }

        $title = (string)($config['title'] ?? '') ?: $module;

        // 前端 api 封装的位置：框架自带模块平铺在 `api/`，业务插件按插件目录收拢。
        // 与仓库现状一致（`api/user.ts` 等），生成物才能被
        // 现有 import 约定直接消费，不用再手工搬文件。
        $apiPath = $plugin === 'cccms'
            ? "frontend/src/api/{$module}.ts"
            : "frontend/src/api/{$plugin}/{$module}.ts";
        $apiImport = $plugin === 'cccms'
            ? "@/api/{$module}"
            : "@/api/{$plugin}/{$module}";

        return [
            'plugin'    => $plugin,
            'table'     => $bare,
            'tableFull' => $prefix . $bare,
            'module'    => $module,
            'Module'    => self::pascal($module),
            'ModuleLogic' => self::pascal($module) . 'Logic',
            'title'     => $title,
            'pk'        => $pk,
            'columns'   => $columns,
            'fields'    => array_values(array_filter($columns, static fn ($c) => !in_array($c['name'], self::IGNORE_FIELDS, true))),
            'menuSlug'  => "{$plugin}:{$module}",
            'path'      => "/{$plugin}/{$module}",
            'component' => "{$plugin}/{$module}/index",
            'apiPath'   => $apiPath,
            'apiImport' => $apiImport,
            // 迁移文件名带时间戳：按名排序即执行顺序，且两次生成不会互相覆盖
            'migration' => date('YmdHis') . "_create_{$module}.sql",
        ];
    }

    /**
     * 数据权限声明（按表结构生成）。
     *
     * 生成器决定的是「新插件的默认路径」，所以必须给出一个**可用**的声明，
     * 而不是留空：留空会退化成「按 create_by / dept_id 走基线」，
     * 表里没有这两列就会拼出不存在的列、查询直接报错。
     *
     * @param array<string,mixed> $c 生成上下文（含 columns）
     * @return array{decl:array<int,string>,extra:array<int,string>,needsDb:bool}
     */
    private static function dataScopeSnippet(array $c): array
    {
        $hasOwner = self::hasColumn($c, 'create_by');
        $hasDept  = self::hasColumn($c, 'dept_id');

        if ($hasOwner && $hasDept) {
            return [
                'decl' => [
                    '',
                    '    /**',
                    '     * 数据权限：表里有 create_by 与 dept_id，按默认语义即可。',
                    '     *   - 仅本人 = create_by 是我；',
                    '     *   - 本部门 = dept_id 落在我可见的部门集合里。',
                    '     */',
                    "    protected \$dataScope = ['owner' => 'create_by'];",
                ],
                'extra'   => [],
                'needsDb' => false,
            ];
        }

        if ($hasOwner) {
            return [
                'decl' => [
                    '',
                    '    /**',
                    '     * 数据权限：有 create_by 但没有 dept_id，',
                    '     * 「本部门」需要把 create_by 落到「可见部门下的用户」。',
                    '     */',
                    '    protected $dataScope = [',
                    "        'owner' => 'create_by',",
                    "        'dept'  => [self::class, 'deptScope'],",
                    '    ];',
                ],
                'extra' => [
                    '',
                    '    /** 「本部门 / 及以下」：把 create_by 落到「可见部门下的用户」 */',
                    '    public static function deptScope($query, array $deptIds): void',
                    '    {',
                    '        $userIds = $deptIds === []',
                    '            ? []',
                    "            : Db::name('user_dept')->whereIn('dept_id', \$deptIds)->column('user_id');",
                    '',
                    '        // fail-closed：没有可匹配的成员时不能放行任何数据',
                    "        \$query->whereIn('create_by', \$userIds ?: [0]);",
                    '    }',
                ],
                'needsDb' => true,
            ];
        }

        return [
            'decl' => [
                '',
                '    /**',
                '     * 数据权限：表里没有 create_by（无法判定归属），已跳过预设基线。',
                '     * 需要按人 / 部门隔离时：补一个归属字段并改成对应声明，或登记为受控表后用自定义规则。',
                '     */',
                "    protected \$dataScope = ['no_baseline' => true];",
            ],
            'extra'   => [],
            'needsDb' => false,
        ];
    }

    /**
     * 由表结构推导可写字段（排除主键与系统维护列）。
     *
     * @param  array<string,mixed> $c
     * @return string[]
     */
    private static function writableFields(array $c): array
    {
        $pk = (string)($c['pk'] ?? 'id');

        $out = [];
        foreach ((array)($c['columns'] ?? []) as $column) {
            $name = (string)($column['name'] ?? '');
            if ($name === '' || $name === $pk || in_array($name, self::SYSTEM_COLUMNS, true)) {
                continue;
            }
            $out[] = $name;
        }

        return $out;
    }

    /** @param array<string,mixed> $c */
    private static function hasColumn(array $c, string $name): bool
    {
        foreach ((array)($c['columns'] ?? []) as $column) {
            if (($column['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * 登记菜单（type=2）。已有同名 node 则不覆盖。
     *
     * @param array<string,mixed> $c
     * @return array{slug:string,title:string,path:string,component:string}
     */
    private static function registerMenu(array $c): array
    {
        $exists = Menu::where('node', $c['menuSlug'])->find();

        if (!$exists) {
            // 挂到该插件的目录节点下（若存在）
            $parentId = (int)Menu::where('node', $c['plugin'])->where('type', 1)->value('id');
            if ($parentId > 0) {
                Menu::create([
                    'parent_id' => $parentId,
                    'type'      => 2,
                    'title'     => $c['title'],
                    'path'      => $c['path'],
                    'component' => $c['component'],
                    'icon'      => 'icon-apps',
                    'sort'      => 99,
                    'node'      => $c['menuSlug'],
                    'status'    => 1,
                ]);
            }
        }

        return [
            'slug'      => $c['menuSlug'],
            'title'     => $c['title'],
            'path'      => $c['path'],
            'component' => $c['component'],
        ];
    }
}
