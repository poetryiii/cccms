<?php

declare(strict_types=1);

namespace plugin\cccms\support\storage;

use plugin\cccms\support\SysConfig;

/** 依配置解析存储驱动。 */
final class StorageManager
{
    /** @var array<string,StorageDriver> */
    private static array $drivers = [];

    public static function driver(?string $name = null): StorageDriver
    {
        $name = $name ?: self::current();

        return self::$drivers[$name] ??= match ($name) {
            'oss'   => new OssDriver(),
            'cos'   => new CosDriver(),
            'qiniu' => new QiniuDriver(),
            'tos'   => new TosDriver(),
            default => new LocalDriver(),
        };
    }

    /** 当前驱动：优先取后台配置（upload.storage_driver），非法值回退 local */
    public static function current(): string
    {
        $name = SysConfig::getString('upload.storage_driver')
            ?: (string)config('plugin.cccms.filesystem.driver', 'local');

        return in_array($name, self::drivers(), true) ? $name : 'local';
    }

    /** @return string[] 已支持的驱动标识 */
    public static function drivers(): array
    {
        return ['local', 'oss', 'cos', 'qiniu', 'tos'];
    }

    /**
     * 云驱动对应的 composer 包与 SDK 入口类。
     *
     * 阿里云 / 腾讯云 / 七牛云三份 SDK 在 `composer.json` 里是 suggest（按需安装）：
     * 多数项目只用本地存储，为它们常驻三个云 SDK 会把安装体积与漏洞面一起放大。
     * 这张表是**唯一事实来源** —— 驱动类据此判断「装了没」，`cccms:doctor` 据此提前
     * 拦住「启用了驱动但没装 SDK」。TOS 对象存储 走标准 AWS SigV4 + Guzzle，无需任何
     * 厂商 SDK，故返回 null（与本地驱动同口径）。
     *
     * @return array{package:string,class:string}|null 本地 / TOS 驱动返回 null
     */
    public static function sdk(string $driver): ?array
    {
        return match ($driver) {
            'oss'   => ['package' => 'aliyuncs/oss-sdk-php', 'class' => \OSS\OssClient::class],
            'cos'   => ['package' => 'qcloud/cos-sdk-v5', 'class' => \Qcloud\Cos\Client::class],
            'qiniu' => ['package' => 'qiniu/php-sdk', 'class' => \Qiniu\Auth::class],
            default => null,
        };
    }
}
