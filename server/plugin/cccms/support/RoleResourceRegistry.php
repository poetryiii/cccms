<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use Throwable;

/**
 * 「角色 → 业务资源」的**类型注册表**。
 *
 * ## 为什么要有这一层
 *
 * 资源授权的机制是横切的：表 `sys_role_resource`、白名单解析（{@see RoleResourceGrant}）、
 * 越权 403、管理界面，这些都该留在基座。但「有哪些资源类型」是业务事实 ——
 * 业务资源由各业务插件自行登记，跟基座没有任何关系。
 * 把类型硬编码在基座里，后果是基座认识每个插件的业务名词：新增插件要改基座并发版，
 * 插件下线删不干净，更容易出现「字典里登记了，但没人读」的假授权。
 *
 * 所以类型由插件自己登记，沿用项目里 `db/menu.php`、`db/config.php` 的约定：
 *
 * ```php
 * // plugin/{name}/db/role_resource.php
 * return [
 *     'your_biz_type' => [
 *         'label'   => '业务对象',
 *         'options' => [SomeScope::class, 'options'], // 可选：候选列表（远程搜索）
 *     ],
 *     // 简写（没有候选项时）
 *     'plain_type' => '另一个业务对象',
 * ];
 * ```
 *
 * 基座源码里不出现任何具体业务类型字面量（有用例钉住），新增/下线插件都不必改基座。
 *
 * 基座只做三件事：
 *   1. 合并各插件声明的类型（{@see self::all()}）；
 *   2. 校验「写入/查询的 type 是否被登记过」，避免配了授权却没有代码读；
 *   3. 有 `options` 时把调用**转发**给插件。
 *
 * `options` 存的是 callable，基座不认识那个类 —— 依赖方向始终是「插件 → 基座」，
 * 基座不 import 任何业务类。
 *
 * 未登记的类型一律拒绝：这是这套机制唯一的纪律，缺了就退化成「随便填个 type 都能存」。
 */
final class RoleResourceRegistry
{
    /** 插件登记文件（静态数据放插件 db/ 目录，与 menu/config 一致） */
    private const GLOB = '/plugin/*/db/role_resource.php';

    /**
     * 进程内缓存。webman 常驻进程：新增/删除登记文件后需要 reload 才生效（与菜单同步同一节奏）。
     *
     * @var array<string, array{label:string, options:callable|null}>|null
     */
    private static ?array $types = null;

    /**
     * 全部已登记类型。
     *
     * @return array<string, array{label:string, options:callable|null}>
     */
    public static function all(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }

        $types = [];
        foreach (glob(base_path() . self::GLOB) ?: [] as $file) {
            try {
                $declared = require $file;
            } catch (Throwable $e) {
                // 某个插件的登记文件坏了不能拖垮整个角色页：记日志、跳过
                Log::warning('[role_resource] 登记文件解析失败：' . $file . '：' . $e->getMessage());
                continue;
            }

            if (!is_array($declared)) {
                continue;
            }

            foreach ($declared as $type => $meta) {
                $type = trim((string)$type);
                if ($type === '') {
                    continue;
                }

                $meta    = is_string($meta) ? ['label' => $meta] : (array)$meta;
                $options = $meta['options'] ?? null;

                $types[$type] = [
                    'label' => trim((string)($meta['label'] ?? '')) ?: $type,
                    // 插件类不存在（插件未部署）时 is_callable 为 false，安全退化
                    'options' => is_callable($options) ? $options : null,
                ];
            }
        }

        return self::$types = $types;
    }

    public static function has(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    public static function label(string $type): string
    {
        return (string)(self::all()[$type]['label'] ?? $type);
    }

    /**
     * 前端下拉用的类型字典。
     *
     * @return list<array{value:string,label:string,remote:bool}>
     */
    public static function types(): array
    {
        $out = [];
        foreach (self::all() as $type => $meta) {
            // remote = 该类型能给出候选列表，前端据此决定用「远程多选」还是「手输 ID」
            $out[] = ['value' => (string)$type, 'label' => $meta['label'], 'remote' => $meta['options'] !== null];
        }

        return $out;
    }

    /**
     * 转发给插件取候选资源。
     *
     * @return list<array{value:string,label:string}>|null null = 该类型没有登记 provider（前端退回手输）
     */
    public static function options(string $type, string $keyword = '', int $limit = 30): ?array
    {
        $provider = self::all()[$type]['options'] ?? null;
        if ($provider === null) {
            return null;
        }

        try {
            $raw = $provider($keyword, $limit);
        } catch (Throwable $e) {
            // 插件表没建好 / SQL 出错：不要 500，让管理员仍能退回手输
            Log::warning('[role_resource] 候选查询失败：' . $type . '：' . $e->getMessage());

            return null;
        }

        $items = [];
        foreach ((array)$raw as $row) {
            if (is_scalar($row)) {
                $items[(string)$row] = (string)$row;
                continue;
            }

            $row   = (array)$row;
            $value = trim((string)($row['value'] ?? $row['id'] ?? ''));
            if ($value === '') {
                continue;
            }
            $items[$value] = trim((string)($row['label'] ?? $row['name'] ?? '')) ?: $value;
        }

        $out = [];
        foreach ($items as $value => $label) {
            $out[] = ['value' => (string)$value, 'label' => $label];
        }

        return $out;
    }

    /**
     * 运行时登记（测试与非常规部署用；常规的做法是插件 `db/role_resource.php`）。
     */
    public static function register(string $type, string $label, ?callable $options = null): void
    {
        self::all();
        self::$types[$type] = ['label' => $label, 'options' => $options];
    }

    /** 清空缓存（测试用；改过登记文件后调用一次即可重新扫描） */
    public static function reset(): void
    {
        self::$types = null;
    }
}
