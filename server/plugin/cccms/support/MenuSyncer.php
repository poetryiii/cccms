<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\model\Menu;
use think\facade\Db;

/**
 * 菜单同步：把 `db/menu.php` 的声明式目录/菜单写进 `sys_menu`。
 *
 * 抽成 support 是为了让 CLI（`cccms:refresh --scope=menu`）与后台「系统同步」接口
 * 共用同一份逻辑，避免出现「命令行跑一遍、界面跑一遍结果不一致」。
 *
 * 语义：
 *   - 按 `slug` 找行，找到就更新（parent_id / title / path / component / icon / sort），
 *     并**自动把回收站里的节点恢复**（声明式源文件仍是权威）；
 *   - 找不到就新建；
 *   - `['slug' => 'xxx', 'remove' => true]` 是废弃占位：删除该节点（含子树）与对应角色授权。
 */
final class MenuSyncer
{
    /**
     * 声明清单缓存（进程内）。
     *
     * 菜单树、漂移检查、界面保存校验都会读它，一次请求里可能调三次；
     * `db/menu.php` 只在发版时变，进程重启后自然失效（同步流程也会主动清空）。
     *
     * @var array<string,mixed>|null
     */
    private static ?array $declaredCache = null;

    /** 声明式源文件路径 */
    public static function path(): string
    {
        return base_path() . '/plugin/cccms/db/menu.php';
    }

    /**
     * 所有插件的菜单声明文件（cccms 自身排最前，其余按路径排序）。
     *
     * 业务插件只要提供 `plugin/{插件}/db/menu.php`，即会被同步进 sys_menu，
     * 无需改动框架代码。
     *
     * @return array<int,string>
     */
    public static function menuFiles(): array
    {
        $files = glob(base_path() . '/plugin/*/db/menu.php') ?: [];
        $cccms = self::path();
        usort($files, static function (string $a, string $b) use ($cccms): int {
            if ($a === $cccms) {
                return -1;
            }
            if ($b === $cccms) {
                return 1;
            }
            return strcmp($a, $b);
        });
        return $files;
    }

    /**
     * 同步所有插件的菜单声明（cccms + 各业务插件）。
     *
     * @return array{created:int,updated:int,removed:int,perPlugin:array<string,array{created:int,updated:int,removed:int}>}
     */
    public static function syncAll(): array
    {
        $total = ['created' => 0, 'updated' => 0, 'removed' => 0, 'perPlugin' => []];

        foreach (self::menuFiles() as $file) {
            $plugin = self::pluginNameOf($file);
            $result = self::sync($file);

            $total['created'] += $result['created'];
            $total['updated'] += $result['updated'];
            $total['removed'] += $result['removed'];
            $total['perPlugin'][$plugin] = $result;
        }

        return $total;
    }

    /** 由菜单文件路径推断插件名（.../plugin/{插件}/db/menu.php → {插件}） */
    private static function pluginNameOf(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);
        if (preg_match('#/plugin/([^/]+)/db/menu\.php$#', $normalized, $m) === 1) {
            return $m[1];
        }

        return 'unknown';
    }

    /**
     * @param  string|null $file 自定义源文件（测试用）
     * @return array{created:int,updated:int,removed:int}
     */
    public static function sync(?string $file = null): array
    {
        // 同步可能发生在声明文件刚被更新之后，缓存必须作废再读
        self::forget();

        $file ??= self::path();
        if (!is_file($file)) {
            throw new ApiException('未找到 db/menu.php', ErrorCode::INTERNAL_ERROR);
        }

        $tree = (array)include $file;

        $created = 0;
        $updated = 0;
        $removed = 0;
        foreach ($tree as $node) {
            self::syncNode((array)$node, 0, $created, $updated, $removed);
        }

        // 菜单节点变更（含恢复 / 删除）会影响权限与可见菜单，作废权限缓存
        PermissionCache::bump();

        return ['created' => $created, 'updated' => $updated, 'removed' => $removed];
    }

    /**
     * 声明式菜单的全量清单（`slug => 声明内容`）。
     *
     * 供「声明是基线，界面只能微调」这条规则使用（序号 9）：界面改菜单前先看这个节点
     * 是否由 `db/menu.php` 声明；声明过的节点改结构（父级 / 路由 / 组件 / 类型）会被拒绝，
     * 因为下一次 `cccms:refresh --scope=menu` 必然把它覆盖回去 —— 当场拦住比事后被覆盖好。
     *
     * `['slug' => x, 'remove' => true]` 是废弃占位，单独收在 `__removed__` 里。
     *
     * `__removed__` 是废弃占位集合（`slug => true`），消费方用前先摘掉它。
     *
     * @return array<string,mixed>
     */
    public static function declared(): array
    {
        if (self::$declaredCache !== null) {
            return self::$declaredCache;
        }

        $out = [];
        foreach (self::menuFiles() as $file) {
            if (!is_file($file)) {
                continue;
            }
            $tree = (array)include $file;
            self::walkDeclared($tree, '', self::pluginNameOf($file), $out);
        }

        return self::$declaredCache = $out;
    }

    /** 清空声明缓存（同步 / 切换插件后调用；测试也用它避免互相污染） */
    public static function forget(): void
    {
        self::$declaredCache = null;
    }

    /** 某个节点是否由声明文件管理（按钮节点返回 false：它们由 `#[Permission]` 注解生成） */
    public static function isDeclared(string $slug): bool
    {
        $declared = self::declared();

        return $slug !== '' && isset($declared[$slug]);
    }

    /**
     * 声明与库的漂移（序号 9）。
     *
     * 只比**结构字段**（父级 / 类型 / 路由 / 组件）：标题、图标、排序属于允许在界面上
     * 微调的部分，下次同步会被覆盖，但不算「声明失效」。
     *
     * @return array{
     *     missing:list<string>,
     *     extra:list<string>,
     *     mismatch:array<string,list<string>>,
     *     buttons_missing:list<string>,
     *     buttons_extra:list<string>
     * }
     */
    public static function drift(): array
    {
        $declared = self::declared();
        $removed  = (array)($declared['__removed__'] ?? []);
        unset($declared['__removed__']);

        $rows = Db::name('menu')
            ->whereIn('type', [1, 2])
            ->field('id,node,parent_id,type,path,component,delete_time')
            ->select()->toArray();

        $byId   = [];
        $byNode = [];
        foreach ($rows as $row) {
            $byId[(int)$row['id']] = $row;
            if ((string)$row['node'] !== '') {
                $byNode[(string)$row['node']] = $row;
            }
        }

        $missing  = [];
        $mismatch = [];
        foreach ($declared as $slug => $spec) {
            if (isset($removed[$slug])) {
                // 声明里已标记废弃：库里还活着就是漂移（refresh 会删掉它）
                if (isset($byNode[$slug]) && empty($byNode[$slug]['delete_time'])) {
                    $mismatch[$slug][] = 'should_remove';
                }
                continue;
            }

            $row = $byNode[$slug] ?? null;
            if ($row === null || !empty($row['delete_time'])) {
                $missing[] = $slug;
                continue;
            }

            $parentNode = (int)$row['parent_id'] === 0
                ? ''
                : (string)($byId[(int)$row['parent_id']]['node'] ?? '');

            $diff = [];
            if ($parentNode !== $spec['parent']) {
                $diff[] = 'parent';
            }
            if ((int)$row['type'] !== $spec['type']) {
                $diff[] = 'type';
            }
            if ((string)($row['path'] ?? '') !== $spec['path']) {
                $diff[] = 'path';
            }
            if ((string)($row['component'] ?? '') !== $spec['component']) {
                $diff[] = 'component';
            }
            if ($diff !== []) {
                $mismatch[$slug] = $diff;
            }
        }

        $extra = [];
        foreach ($byNode as $slug => $row) {
            if (!empty($row['delete_time'])) {
                continue;
            }
            if (!isset($declared[$slug]) && !isset($removed[$slug])) {
                $extra[] = $slug;
            }
        }

        // 按钮节点：注解改了但没跑同步时，库里没有对应节点 → 授权树里勾不到、接口却已校验，
        // 表现为「按钮不显示、接口 403」。把缺口直接列出来，比让人对着注解逐个核对快得多。
        $items   = array_merge(PermScanner::scanAllPlugins(), PermScanner::extraButtons());
        $inCode  = array_values(array_filter(array_map(
            static fn (array $item): string => (string)($item['slug'] ?? ''),
            $items
        )));
        $inDb = array_map('strval', Db::name('menu')->where('type', 3)->whereNull('delete_time')->column('node'));

        return [
            'missing'        => $missing,
            'extra'          => $extra,
            'mismatch'       => $mismatch,
            'buttons_missing' => array_values(array_diff($inCode, $inDb)),
            'buttons_extra'   => (new PermScanner())->zombieNodes($items),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $nodes
     * @param array<string,array<string,mixed>> $out
     */
    private static function walkDeclared(array $nodes, string $parent, string $plugin, array &$out): void
    {
        foreach ($nodes as $node) {
            $slug = (string)($node['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            if (!empty($node['remove'])) {
                $out['__removed__'][$slug] = true;
                continue;
            }

            $out[$slug] = [
                'plugin'    => $plugin,
                'parent'    => $parent,
                'type'      => (int)($node['type'] ?? 1),
                'title'     => (string)($node['title'] ?? ''),
                'path'      => (string)($node['path'] ?? ''),
                'component' => (string)($node['component'] ?? ''),
                'icon'      => (string)($node['icon'] ?? ''),
                'sort'      => (int)($node['sort'] ?? 0),
            ];

            foreach ($node['children'] ?? [] as $child) {
                if (is_array($child)) {
                    self::walkDeclared([$child], $slug, $plugin, $out);
                }
            }
        }
    }

    /** @param array<string,mixed> $node */
    private static function syncNode(array $node, int $parentId, int &$created, int &$updated, int &$removed): void
    {
        // 废弃节点：删除该节点（含子节点）与角色授权
        if (!empty($node['remove'])) {
            self::removeNode((string)($node['slug'] ?? ''), $removed);

            return;
        }

        $slug = (string)($node['slug'] ?? '');
        if ($slug === '') {
            return;
        }

        // withTrashed()：下面要判断「是否躺在回收站里」并顺带恢复，
        // 模型默认排除已删数据，不加会永远查不到，恢复逻辑形同虚设
        $existing = Menu::withTrashed()->where('node', $slug)->find();

        $data = [
            'parent_id' => $parentId,
            'type'      => (int)($node['type'] ?? 1),
            'title'     => $node['title'] ?? '',
            'path'      => $node['path'] ?? '',
            'component' => $node['component'] ?? '',
            'icon'      => $node['icon'] ?? '',
            'sort'      => (int)($node['sort'] ?? 0),
            'status'    => 1,
        ];

        if ($existing) {
            /*
             * 声明式源文件里仍有该节点 → 若在回收站里则一并恢复。
             *
             * ⚠️ 恢复必须走**查询构造器**，不能写成 `$data['delete_time'] = null` + `save()`：
             * think-orm 的 SoftDelete 在「已软删」状态下 save() 不会把 delete_time 改回 NULL
             * （它只更新其它字段），于是「自动恢复」形同虚设 ——
             * 表现为 menu-sync 每次都报「更新 N」，但那几个菜单**永远不出现在界面上**，
             * 因为它们还躺在回收站里（`userTree` 会过滤掉软删节点）。
             *
             * 触发场景：某功能下线（菜单被软删）后又重新声明回来。
             */
            if (!empty($existing->delete_time)) {
                Db::name('menu')->where('id', (int)$existing->id)->update(['delete_time' => null]);
            }
            $existing->save($data);
            $id = (int)$existing->id;
            $updated++;
        } else {
            $menu = new Menu();
            $menu->save(array_merge($data, ['node' => $slug]));
            $id = (int)$menu->id;
            $created++;
        }

        foreach ($node['children'] ?? [] as $child) {
            self::syncNode((array)$child, $id, $created, $updated, $removed);
        }
    }

    /** 删除已废弃的节点（含其子节点）及其角色授权 */
    private static function removeNode(string $slug, int &$removed): void
    {
        if ($slug === '') {
            return;
        }
        $menu = Menu::where('node', $slug)->find();
        if (!$menu) {
            return;
        }

        self::purge((int)$menu->id, $removed);
    }

    private static function purge(int $id, int &$removed): void
    {
        foreach (Menu::where('parent_id', $id)->column('id') as $childId) {
            self::purge((int)$childId, $removed);
        }

        $node = (string)Menu::where('id', $id)->value('node');
        // 软删必须用 destroy()：Menu::where('id', $id)->delete() 会走 Query 的物理删除路径，
        // 与 SoftDelete 注入的软删选项冲突，实际返回 0 行、什么都没删。
        Menu::destroy($id);
        if ($node !== '') {
            Db::name('role_node')->where('node', $node)->delete();
        }
        $removed++;
    }
}
