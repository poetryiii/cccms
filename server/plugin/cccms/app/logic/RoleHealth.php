<?php

declare(strict_types=1);

namespace plugin\cccms\app\logic;

use plugin\cccms\support\I18n;
use plugin\cccms\support\SoftDelete;
use think\facade\Db;

/**
 * 角色授权体检：把「勾完看起来没事、用起来才发现不对」的组合报出来。
 *
 * **只提示，不拦截保存** —— 这些是"可疑"而不是"非法"：
 * 确实存在只给菜单不给按钮的角色（纯查看入口），也可能先存个大概再补细节。
 *
 * 两条规则都只看 slug 结构，不依赖任何业务语义：
 *
 *   1. 授了按钮（≥3 段），但它归属的菜单没有授 ——
 *      前端菜单树按 `node` 精确匹配，缺菜单就不会注册路由，
 *      人点不到那个页面，接口却仍然调得通（`CheckAuth` 只校验按钮 slug）。
 *   2. 授了菜单，但它下面一个按钮都没有 ——
 *      进得去页面，但一个操作按钮都不显示，等于只能干看。
 *
 * 判定必须基于**有效节点**（自身 + 继承）：子角色只授按钮是正常写法，
 * 它的父角色往往已经把菜单给了，只看自身会误报。
 */
final class RoleHealth
{
    /** `sys_menu.type`：2 = 菜单（1 目录 / 3 按钮） */
    private const TYPE_MENU = 2;

    /**
     * @param array<int, string> $nodes 有效权限节点（自身 + 继承）
     *
     * @return list<string> 已翻译的提示文案；空数组表示没发现问题
     */
    public static function check(array $nodes): array
    {
        $nodes = array_values(array_unique(array_filter(
            array_map('strval', $nodes),
            static fn (string $node): bool => $node !== ''
        )));

        // 空角色不体检：新建时先存空壳、回头再配是正常做法
        if ($nodes === []) {
            return [];
        }

        $granted = array_flip($nodes);
        $menus   = self::menuIndex();
        $out     = [];

        foreach ($nodes as $node) {
            $pos = strrpos($node, ':');
            if ($pos === false) {
                continue;
            }

            $parent = substr($node, 0, $pos);

            // 父节点必须是**已存在的菜单**才提醒：目录（type=1）与不存在的节点不构成这个问题
            if (!isset($granted[$parent])
                && ($menus[$parent]['type'] ?? 0) === self::TYPE_MENU
            ) {
                $out[] = I18n::t('role.health_missing_menu', [
                    'node' => self::title($node, $menus),
                    'menu' => self::title($parent, $menus),
                ]);
            }
        }

        foreach ($nodes as $node) {
            if (($menus[$node]['type'] ?? 0) !== self::TYPE_MENU) {
                continue;
            }

            $prefix = $node . ':';
            foreach ($nodes as $other) {
                if (str_starts_with($other, $prefix)) {
                    continue 2;
                }
            }

            $out[] = I18n::t('role.health_no_action', ['menu' => self::title($node, $menus)]);
        }

        return array_values(array_unique($out));
    }

    /**
     * 节点 → 类型与标题（只含带 `node` 的行，即目录 / 菜单 / 按钮）。
     *
     * @return array<string, array{type:int, title:string}>
     */
    private static function menuIndex(): array
    {
        $rows = SoftDelete::apply(Db::name('menu'))
            ->where('node', '<>', '')
            ->field('node,type,title')
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $row) {
            $node = (string)($row['node'] ?? '');
            if ($node !== '') {
                $out[$node] = [
                    'type'  => (int)($row['type'] ?? 0),
                    'title' => (string)($row['title'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /**
     * 节点标题：优先走语言包（与菜单树同一口径，随 Accept-Language 变），
     * 取不到再退回库里的标题，最后退回 slug —— 宁可显示 slug 也不显示空白。
     *
     * @param array<string, array{type:int, title:string}> $menus
     */
    private static function title(string $slug, array $menus): string
    {
        $key = 'menu.' . $slug;
        if (I18n::has($key)) {
            return I18n::t($key);
        }

        $title = $menus[$slug]['title'] ?? '';

        return $title !== '' ? $title : $slug;
    }
}
