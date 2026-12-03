<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use InvalidArgumentException;

/**
 * 运行环境与「危险功能」的唯一判定入口（P2-8）。
 *
 * 危险功能 = 会写代码 / 覆盖项目文件 / 改库结构的后台能力。放行需同时满足：
 *   1. 目录特征齐全（完整源码仓库，而非线上构建产物，见 `DEV_MARKERS`）；
 *   2. 未被 `APP_ENV=production` 一票否决（显式声明优先于目录自检）；
 *   3. `plugin.cccms.{feature}.enable` 未被显式关闭（未配置 = 自动，见 `featureEnabled()`）。
 *
 * 为什么不是「只判断一个文件」：线上若整仓部署（`git pull` / 镜像里保留前端源码），
 * 单看 `frontend/package.json` 会被误判成开发环境，危险功能就只剩开关一道闸。
 * 因此改为三项特征**同时**存在才算开发布局，并允许运维用 `APP_ENV` 强制否决。
 *
 * 清单集中在 `DANGEROUS`：新增危险功能只改这里，门禁自然一致；未登记的功能名
 * 直接抛异常，不会静默放行。`isDevLayout()` 只缓存「路径是否存在」这一进程级事实，
 * 带 TTL，不涉及请求数据。
 */
final class Environment
{
    /** 开发态标记（展示用：页面上说「缺什么」时以它为代表） */
    public const DEV_MARKER = 'frontend/package.json';

    /**
     * 开发布局特征：**三项同时存在**才认为是完整源码仓库。
     *
     *   - `frontend/package.json`：前端源码（线上只有 `public/` 下的构建产物）
     *   - `frontend/src`：前端源码目录（`dist` 部署没有）
     *   - `.git`：版本库（zip / rsync / 容器镜像部署通常没有）
     *
     * 用 `file_exists()` 而非 `is_file()`：`.git` 是目录。
     */
    private const DEV_MARKERS = [
        'frontend/package.json',
        'frontend/src',
        '.git',
    ];

    /** 显式生产：`APP_ENV=production` 无条件按线上处理（一票否决，优先于目录自检） */
    private const ENV_PRODUCTION = 'production';

    /** 自检结果缓存秒数：兼顾「删掉标记后能很快生效」与「不必每个请求 stat」 */
    private const DEV_CHECK_TTL = 60;

    /**
     * 危险功能注册表：`配置键 => 说明`（配置键为 `plugin.cccms.{key}.enable`）。
     *
     * @var array<string,string>
     */
    public const DANGEROUS = [
        'upgrade'   => '在线升级（拉取上游代码覆盖本地文件）',
        'generator' => '代码生成器（直接写入 Model / Logic / Controller / 路由 / 前端页面）',
    ];

    private static bool $devLayout = false;

    private static int $devLayoutCheckedAt = 0;

    /**
     * 缓存对应的 `APP_ENV` 取值。
     *
     * 环境变量在 worker 进程内不会变，但两条路径会「变」：测试用 `putenv()` 临时改写、
     * 运维 reload 前先改 `.env`。把取值带进缓存键，等于让这两条路径立刻生效，
     * 又不必为此暴露一个 `resetCache()` 之类的副作用 API。
     */
    private static string $devLayoutStamp = '';

    /**
     * 仓库根（server 的上一级）。
     *
     * 注意不是 `base_path()`：那是 server 目录，而 `DEV_MARKER` 相对仓库根。
     * CLI 与 HTTP 走同一条路径，避免两种入口判出不同结果。
     */
    public static function root(): string
    {
        $server = function_exists('base_path') ? base_path() : dirname(__DIR__, 3);

        return rtrim(str_replace('\\', '/', dirname($server)), '/');
    }

    /**
     * 是否被 `APP_ENV=production` 显式否决。
     *
     * 只认 `production` 一个值：留空 = 退回目录自检（默认行为，无需配置）；
     * 写 `development` 也不额外放行 —— 那样等于让「改一个环境变量」就能打开危险功能，
     * 显式声明只能用于**收紧**，不能用于放开。
     */
    public static function isProdForced(): bool
    {
        return strtolower(trim((string)(getenv('APP_ENV') ?: ''))) === self::ENV_PRODUCTION;
    }

    /**
     * 缺失的开发布局特征（空数组 = 三项齐全）。
     *
     * 用途是「把为什么被拦说清楚」，不参与缓存判定；是否先 `clearstatcache()`
     * 由调用方决定（`isDevLayout()` 每次都清，页面提示则不必付出这个成本）。
     *
     * @return list<string>
     */
    public static function missingMarkers(): array
    {
        $root    = self::root();
        $missing = [];

        foreach (self::DEV_MARKERS as $marker) {
            if (!file_exists($root . '/' . $marker)) {
                $missing[] = $marker;
            }
        }

        return $missing;
    }

    /** 是否本地开发布局（三项特征齐全且未被 APP_ENV 否决，带进程内缓存） */
    public static function isDevLayout(): bool
    {
        $stamp = self::isProdForced() ? self::ENV_PRODUCTION : 'auto';
        $now   = time();

        if (self::$devLayoutStamp === $stamp
            && self::$devLayoutCheckedAt !== 0
            && $now - self::$devLayoutCheckedAt < self::DEV_CHECK_TTL) {
            return self::$devLayout;
        }

        clearstatcache();
        self::$devLayout          = $stamp !== self::ENV_PRODUCTION && self::missingMarkers() === [];
        self::$devLayoutCheckedAt = $now;
        self::$devLayoutStamp     = $stamp;

        return self::$devLayout;
    }

    /**
     * 危险功能是否可用：开发布局 **且** 开关未被显式关闭。
     *
     * 开关是**三态**，按 `null` 区分「没配」与「配了 false」：
     *   - `null`（未配置）：自动 —— 过了环境闸即可用，省掉每台开发机都要记得加的一行；
     *   - `true` / `false`：显式开关，主要用于临时禁用或排查「为什么打不开」。
     *
     * 自动模式不降低线上安全性：环境闸在前，`isDevLayout()` 为 false 时这里直接返回 false，
     * 根本走不到开关判断。
     *
     * @throws InvalidArgumentException 功能未在 `DANGEROUS` 登记（防止「新功能忘了接入门禁」）
     */
    public static function featureEnabled(string $feature): bool
    {
        self::assertRegistered($feature);

        if (!self::isDevLayout()) {
            return false;
        }

        $switch = config("plugin.cccms.{$feature}.enable", null);

        // null = 未配置 = 自动放行（仅在已确认是开发布局时才走到这里）
        return $switch === null || (bool)$switch;
    }

    /**
     * 被哪道闸挡住（'' = 未被挡）。页面提示需要区分「怎么打开」与「线上禁止」。
     *
     * @return ''|'environment'|'switch'
     */
    public static function blockedBy(string $feature): string
    {
        self::assertRegistered($feature);

        if (!self::isDevLayout()) {
            return 'environment';
        }

        return self::featureEnabled($feature) ? '' : 'switch';
    }

    private static function assertRegistered(string $feature): void
    {
        if (!isset(self::DANGEROUS[$feature])) {
            throw new InvalidArgumentException(
                "危险功能 {$feature} 未在 Environment::DANGEROUS 登记，不能使用统一门禁"
            );
        }
    }
}
