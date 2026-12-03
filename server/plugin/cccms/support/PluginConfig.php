<?php

declare(strict_types=1);

namespace plugin\cccms\support;

/**
 * 插件配置读取（后台 DB 优先 → db/config.php 的声明默认值兜底）。
 *
 * ## 取值顺序
 *
 *   sys_config（`plugin.{插件}.{键}`，后台可改，秒级生效）
 *     → `PluginConfig::declared()`（`db/config.php` 声明的 `value`）
 *     → 调用方传入的兜底默认值
 *
 * 为什么不是纯 DB：
 *   - DB 故障时 `SysConfig::fromDatabase()` 返回空，纯 DB 会让所有插件参数变成 0/空；
 *   - CLI / 测试 / 全新安装（还没跑 `cccms:refresh --scope=config`）没有配置行；
 *   - 插件被停用又重新启用时，声明默认值是最可靠的「出厂状态」。
 *
 * ## 为什么不做 env 读取
 *
 * 后台可配置项只有一条取值链：sys_config → `db/config.php` 声明默认值。
 * 环境变量里剩下的是框架级 / 部署级键（JWT_SECRET、回调验签密钥、CA 路径、DB
 * 连接等），它们不登记到配置页，也不由本类读取；再读一次 env 只会让「DB 与 env
 * 谁赢」重新变成问题。`tools/env-lint.php` 会阻止把声明项重新写回 .env。
 *
 * ## 留空的语义
 *
 * DB 值为空串 = 「没配过」= 回落声明默认值。要让某个列表项变成空数组，写一行空白即可
 * （`getLines` 的 splitLines 会得到空数组，不再回落到默认值）。
 */
final class PluginConfig
{
    /** 配置键命名空间（与 ConfigSyncer::NS 保持一致） */
    private const NS = 'plugin.';

    /** 完整配置键：`plugin.{插件}.{键}` */
    public static function name(string $plugin, string $key): string
    {
        return self::NS . $plugin . '.' . $key;
    }

    /**
     * 声明文件里的出厂默认值（`plugin/{插件}/db/config.php` 的 value）。
     *
     * 后台可改项的默认值**只在这里定义一份**：既不再写进插件 `config/*.php`，
     * 也不再从 `.env` 的 `getenv()` 读。DB 里没值（全新库未同步 / DB 故障 / CLI）
     * 时，各插件的 Config 类用 declared() 兜底，保证取值链不断。
     *
     * 声明文件是代码，进程内缓存一次即可；改动声明需发版重启，与代码语义一致。
     */
    public static function declared(string $plugin, string $key, mixed $default = null): mixed
    {
        static $cache = [];

        if (!array_key_exists($plugin, $cache)) {
            $map    = [];
            // 没有 webman bootstrap 时（CLI / 单测）也能按目录结构定位声明文件
            $root   = function_exists('base_path') ? base_path() : dirname(__DIR__, 3);
            $file   = $root . '/plugin/' . $plugin . '/db/config.php';
            $rows   = is_file($file) ? (array)require $file : [];
            $prefix = self::NS . $plugin . '.';

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = (string)($row['name'] ?? '');
                if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                    $map[substr($name, strlen($prefix))] = $row['value'] ?? '';
                }
            }

            $cache[$plugin] = $map;
        }

        return $cache[$plugin][$key] ?? $default;
    }

    public static function get(string $plugin, string $key, mixed $default = null): mixed
    {
        $raw = self::raw($plugin, $key);

        return $raw ?? $default;
    }

    public static function getString(string $plugin, string $key, string $default = ''): string
    {
        return (string)self::get($plugin, $key, $default);
    }

    public static function int(string $plugin, string $key, int $default = 0): int
    {
        $raw = self::raw($plugin, $key);

        return ($raw !== null && is_numeric($raw)) ? (int)$raw : $default;
    }

    /**
     * 布尔值必须走 filter_var：PHP 里 `(bool)'false'` 是 **true**，
     * 直接把 DB 里的 "false" 转 bool 会把显式关闭读成开启。
     */
    public static function bool(string $plugin, string $key, bool $default = false): bool
    {
        $raw = self::raw($plugin, $key);
        if ($raw === null) {
            return $default;
        }

        return (bool)filter_var($raw, FILTER_VALIDATE_BOOL);
    }

    /**
     * 多行文本 → 字符串列表（一行一条）。
     *
     * DB 里没有值才回落到默认值；有值（哪怕全是空白行）就按 DB 的来 ——
     * 这样「把白名单清空」是一个可表达的操作，而不是被默认值悄悄填回去。
     *
     * @param list<string> $default
     * @return list<string>
     */
    public static function lines(string $plugin, string $key, array $default = []): array
    {
        $raw = self::raw($plugin, $key);

        return $raw === null ? $default : SysConfig::splitLines($raw);
    }

    /** 原始值；null = 未配置（SysConfig 把空串也视为未配置） */
    private static function raw(string $plugin, string $key): ?string
    {
        $value = SysConfig::get(self::name($plugin, $key));

        return $value === null ? null : (string)$value;
    }
}
