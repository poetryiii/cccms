<?php

declare(strict_types=1);

namespace plugin\cccms\support\Upgrade;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\Environment;
use plugin\cccms\support\ErrorCode;
use Throwable;

/**
 * 升级模块的配置与路径口径（子域拆分的第一步）。
 *
 * 为什么要单独成类：`settings()` 是**所有**同步动作的入口，而它自己又依赖
 * 「配置文件兜底读取」——CLI 与测试进程里没有 webman 配置仓库，`config()` 返回 null。
 * 这段兜底逻辑一旦被改动或漏读，排除清单会被清空，等于把 `.env` / `vendor` / `runtime`
 * 全部纳入覆盖范围。把它和路径解析放在一起，改配置口径时不必翻主流程。
 *
 * 排除清单的**结构性部分**（`SAFETY_EXCLUDE`）写死在这里，配置文件只能追加不能移除。
 */
final class Settings
{
    /**
     * 结构性排除项：**不依赖配置文件**，任何情况下都生效。
     *
     * 覆盖它们轻则站点起不来，重则把线上密钥换成上游示例值：
     * 密钥（`.env`）、依赖（`vendor` / `node_modules`）、运行数据（`runtime`）、构建产物（`dist`）。
     * 配置里的 `exclude` 只能在此基础上**追加**，不能移除 —— 否则配置漏读一次就等于全线放开。
     */
    private const SAFETY_EXCLUDE = [
        '.git',
        'server/.env',
        'server/vendor',
        'server/runtime',
        'frontend/.env',
        'frontend/.env.local',
        'frontend/.env.production',
        'frontend/node_modules',
        'frontend/dist',
    ];

    /**
     * 配置文件兜底读取结果（CLI / 测试进程里没有 webman 配置仓库，避免每次调用都 require）
     *
     * @var array<string, mixed>|null
     */
    private static ?array $fileConfig = null;

    /**
     * 读取本模块配置（缺失项用默认值兜底）。
     *
     * @return array<string,mixed>
     */
    public static function settings(): array
    {
        $defaults = [
            // 与 config/upgrade.php 保持一致：null = 未配置 = 自动（由环境闸决定能否使用）
            'enable'         => null,
            'remotes'        => [],
            'default_source' => '',
            'track'          => 'main',
            'base'           => 'v0.0.1',
            'include'        => [],
            'exclude'        => [],
            'cache_dir'      => 'runtime/cccms-upgrade/repo',
            'state_file'     => 'runtime/cccms-upgrade/state.json',
            'backup_dir'     => 'runtime/cccms-upgrade/backups',
            'git'            => 'git',
        ];

        try {
            $conf = config('plugin.cccms.upgrade');
        } catch (Throwable) {
            $conf = null;
        }

        // CLI / 测试运行器不加载 webman 的插件配置，此时 `config()` 拿到 null。
        // 直接读配置文件兜底（与 Terminal / Realtime 同一口径）：配置读不到就退化成
        // 「只有 SAFETY_EXCLUDE 生效」，绝不能因为读不到配置而把排除清单清空。
        if (!is_array($conf) || $conf === []) {
            $conf = self::fileConfig();
        }

        $settings            = array_merge($defaults, $conf);
        $settings['exclude'] = array_merge(self::SAFETY_EXCLUDE, (array)($settings['exclude'] ?? []));

        return $settings;
    }

    /**
     * 直接读 plugin/cccms/config/upgrade.php（不经 webman 配置仓库）。
     *
     * @return array<string,mixed>
     */
    private static function fileConfig(): array
    {
        if (self::$fileConfig !== null) {
            return self::$fileConfig;
        }

        $file = dirname(__DIR__) . '/config/upgrade.php';
        $conf = is_file($file) ? require $file : [];

        return self::$fileConfig = is_array($conf) ? $conf : [];
    }

    /**
     * 可用同步源。
     *
     * @return array<int,array{key:string,label:string,url:string}>
     */
    public static function sources(): array
    {
        $sources = [];

        foreach ((array)self::settings()['remotes'] as $key => $conf) {
            // 允许简写：'gitee' => 'https://...'
            if (is_string($conf)) {
                $conf = ['url' => $conf];
            }
            if (!is_array($conf)) {
                continue;
            }

            $sources[] = [
                'key'   => (string)$key,
                'label' => (string)($conf['label'] ?? $key),
                'url'   => (string)($conf['url'] ?? ''),
            ];
        }

        return array_values(array_filter($sources, static fn (array $s): bool => $s['url'] !== ''));
    }

    /** 默认源 key（配置无效时退化为第一个可用源） */
    public static function defaultSource(): string
    {
        $configured = (string)self::settings()['default_source'];
        $keys       = array_column(self::sources(), 'key');

        if ($configured !== '' && in_array($configured, $keys, true)) {
            return $configured;
        }

        return (string)($keys[0] ?? '');
    }

    /**
     * 解析源：不传用默认源；key 非法则报错。
     *
     * @return array{key:string,label:string,url:string}
     */
    public static function resolveSource(?string $source = null): array
    {
        $all = self::sources();
        if ($all === []) {
            throw new ApiException('未配置任何上游仓库地址（plugin.cccms.upgrade.remotes）', ErrorCode::INTERNAL_ERROR);
        }

        $key = $source !== null && $source !== '' ? $source : self::defaultSource();

        foreach ($all as $item) {
            if ($item['key'] === $key) {
                return $item;
            }
        }

        $keys = implode(' / ', array_column($all, 'key'));

        throw new ApiException("未知的同步源「{$key}」，可用：{$keys}", ErrorCode::PARAM_INVALID);
    }

    /** 项目根（server 的上一级，即仓库根）；与危险功能门禁共用同一路径判定 */
    public static function root(): string
    {
        return Environment::root();
    }

    /** 项目根内的相对路径 → 绝对路径 */
    public static function path(string $relative): string
    {
        return self::root() . '/' . ltrim(str_replace('\\', '/', $relative), '/');
    }

    /** 绝对路径 → 项目根内的相对路径 */
    public static function relative(string $absolute): string
    {
        $absolute = str_replace('\\', '/', $absolute);
        $root     = self::root() . '/';

        return str_starts_with($absolute, $root) ? substr($absolute, strlen($root)) : $absolute;
    }

    /** 配置里的目录项（相对 server 根）→ 绝对路径；已是绝对路径则原样返回 */
    public static function resolve(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (preg_match('#^([A-Za-z]:/|/)#', $path) === 1) {
            return $path;
        }

        return rtrim(str_replace('\\', '/', base_path()), '/') . '/' . ltrim($path, '/');
    }

    /** 某个源的缓存仓库目录（每个源独立一份，互不干扰） */
    public static function repoDir(string $source): string
    {
        return self::resolve((string)self::settings()['cache_dir']) . '/' . $source;
    }

    public static function stateFile(): string
    {
        return self::resolve((string)self::settings()['state_file']);
    }

    public static function backupDir(): string
    {
        return self::resolve((string)self::settings()['backup_dir']);
    }
}
