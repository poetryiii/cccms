<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\Upgrade\Credentials;
use plugin\cccms\support\Upgrade\Manifest;
use plugin\cccms\support\Upgrade\Report;
use plugin\cccms\support\Upgrade\Settings;
use plugin\cccms\support\Upgrade\StateStore;

/**
 * 升级器：本地文件指纹、已执行状态与结果摘要。
 *
 * 指纹是判断「历史迁移被改过」的唯一依据 —— doctor 的 migrate 组就靠它；
 * 这里算错会让改过的历史文件看起来没动过。
 *
 * 由 `Upgrader` 组合。
 */
trait UpgraderStateTrait
{
    // ---------------------------------------------------------------------
    // 对外入口（实现见 Upgrade\* 子域，签名保持不变）
    // ---------------------------------------------------------------------

    /**
     * 读取本模块配置（缺失项用默认值兜底）。
     *
     * @return array<string,mixed>
     */
    public static function settings(): array
    {
        return Settings::settings();
    }

    /**
     * 可用同步源。
     *
     * @return array<int,array{key:string,label:string,url:string}>
     */
    public static function sources(): array
    {
        return Settings::sources();
    }

    /** 默认源 key（配置无效时退化为第一个可用源） */
    public static function defaultSource(): string
    {
        return Settings::defaultSource();
    }

    /**
     * 解析源：不传用默认源；key 非法则报错。
     *
     * @return array{key:string,label:string,url:string}
     */
    public static function resolveSource(?string $source = null): array
    {
        return Settings::resolveSource($source);
    }

    /** 项目根（server 的上一级，即仓库根）；与危险功能门禁共用同一路径判定 */
    public static function root(): string
    {
        return Settings::root();
    }

    /** 项目根内的相对路径 → 绝对路径 */
    public static function path(string $relative): string
    {
        return Settings::path($relative);
    }

    /** 绝对路径 → 项目根内的相对路径 */
    public static function relative(string $absolute): string
    {
        return Settings::relative($absolute);
    }

    /**
     * 是否被排除（仅供目录剪枝与文件判断复用）。
     *
     * 密钥文件按文件名判定、其余按配置里的路径前缀判定（必须按目录边界匹配）。
     */
    public static function excluded(string $relative): bool
    {
        return Manifest::excluded($relative);
    }

    /** 是否属于同步范围（未被排除，且命中 include 白名单——白名单为空即全部） */
    public static function accepts(string $relative): bool
    {
        return Manifest::accepts($relative);
    }

    /**
     * 内容摘要：文本先归一化行尾，二进制（含 NUL）原样哈希。
     */
    public static function digest(string $content): string
    {
        return Manifest::digest($content);
    }

    /** 文件摘要；文件不存在返回 null */
    public static function digestFile(string $path): ?string
    {
        return Manifest::digestFile($path);
    }

    /**
     * 扫描本地文件（按 include / exclude 过滤，被排除的目录整体剪枝）。
     *
     * @return array<string,string> 相对路径 => sha1
     */
    public static function scanLocal(): array
    {
        return Manifest::scanLocal();
    }

    /**
     * 去掉 URL 里的凭据：`https://user:token@host/...` → `https://***@host/...`。
     */
    public static function maskCredentials(string $text): string
    {
        return Credentials::maskCredentials($text);
    }

    /**
     * 读取基线状态（空数组代表尚未初始化）。
     *
     * @return array<string,mixed>
     */
    public static function state(): array
    {
        return StateStore::state();
    }

    public static function initialized(): bool
    {
        return StateStore::initialized();
    }

    /**
     * 当前版本信息（界面顶部展示）
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        return StateStore::current();
    }

    /**
     * 分类计数。
     *
     * @param  array<string,string> $items
     * @return array<string,int>
     */
    public static function summarize(array $items): array
    {
        return Report::summarize($items);
    }

    /**
     * 用文字概括一份计划（命令输出与监控摘要共用）
     *
     * @param array<string, mixed> $plan
     */
    public static function summarizeText(array $plan): string
    {
        return Report::summarizeText($plan);
    }
}
