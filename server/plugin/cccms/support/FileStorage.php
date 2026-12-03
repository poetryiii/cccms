<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\support\storage\StorageDriver;
use plugin\cccms\support\storage\StorageManager;
use Webman\Http\UploadFile;

/**
 * 附件存储门面：委托给当前配置的驱动（local / oss / cos / qiniu）。
 *
 * 注意：`url()` 使用**当前**驱动生成，切换存储后端后历史数据需迁移（见 README）。
 */
final class FileStorage
{
    /**
     * @param  int|null $maxBytes 本次允许的最大字节数；null = 用 `upload.max_size`
     *                           （分片上传合并后的文件上限更高，由调用方显式传入）
     * @return array{path:string,name:string,original_name:string,url:string,size:int,mime:string,ext:string,hash:string}
     */
    public static function upload(UploadFile $file, ?int $maxBytes = null): array
    {
        return StorageManager::driver()->upload($file, $maxBytes);
    }

    /**
     * 把一段内容写入**指定对象路径**（附件上传之外的第二条入口：远程图片落地、日志归档等）。
     *
     * 与 upload() 的区别：不做扩展名 / 体积校验（内容由调用方负责），对象名也不随机 ——
     * 调用方要能靠路径找回 / 判重（头像用内容哈希命名）。
     *
     * @return array{path:string,size:int,hash:string}
     */
    public static function put(string $content, string $path): array
    {
        return StorageManager::driver()->put($content, StorageDriver::assertPath($path));
    }

    /**
     * 把对象读回本地文件（流式）。失败返回 false，驱动不支持回读时抛 `ApiException`。
     *
     * 用于离线处理（存量附件回填、转码）：这些场景拿不到上传时的临时文件。
     */
    public static function downloadTo(string $path, string $localPath): bool
    {
        return StorageManager::driver()->downloadTo(StorageDriver::assertPath($path), $localPath);
    }

    public static function delete(string $path): void
    {
        // 路径来自库表：在门面处统一围栏，不依赖每个驱动各自记得校验
        StorageManager::driver()->delete(StorageDriver::assertPath($path));
    }

    public static function url(string $path): string
    {
        return StorageManager::driver()->url(StorageDriver::assertPath($path));
    }

    /** 当前生效的驱动名（来自 upload.storage_driver） */
    public static function driver(): string
    {
        return StorageManager::current();
    }

    /**
     * 本地驱动的物理路径（不存在 / 越界返回 null）。
     *
     * `realpath` + 前缀围栏：`path` 来自库表，不能假定可信；私有附件下载也走这里，
     * 避免 `../` 把 `public/storage` 之外的文件读出去。云存储驱动返回 null（由调用方重定向）。
     */
    public static function localPath(string $path): ?string
    {
        $base = realpath(public_path() . '/storage');
        if ($base === false) {
            return null;
        }

        $real = realpath($base . '/' . ltrim($path, '/'));
        if ($real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return is_file($real) ? $real : null;
    }

    /** 该扩展名是否属于图片（upload.image_ext），供前端决定是否显示缩略图 */
    public static function isImage(string $ext): bool
    {
        return in_array(strtolower($ext), self::imageExtensions(), true);
    }

    /**
     * 当前生效的图片扩展名清单（`upload.image_ext`，未配置时用内置默认）。
     *
     * 单独暴露是为了让 SQL 能直接 `whereIn('ext', ...)`（存量回填只扫可处理的类型），
     * 不要在别处再抄一份默认值。
     *
     * @return array<int,string>
     */
    public static function imageExtensions(): array
    {
        $imageExt = SysConfig::getList('upload.image_ext');

        return $imageExt !== [] ? $imageExt : ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    }
}
