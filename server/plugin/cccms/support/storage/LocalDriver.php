<?php

declare(strict_types=1);

namespace plugin\cccms\support\storage;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\SysConfig;
use support\Log;
use Webman\Http\UploadFile;

/** 本地驱动：落盘 public/storage，同域访问。 */
final class LocalDriver extends StorageDriver
{
    public function upload(UploadFile $file, ?int $maxBytes = null): array
    {
        [$ext, $size, $mime] = $this->validate($file, $maxBytes);

        $path = $this->objectName($ext);
        $full = $this->root() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

        // move() 会自动创建目录
        $file->move($full);

        return $this->result($file, $path, $ext, $size, sha1_file($full) ?: '', $mime);
    }

    public function put(string $content, string $path): array
    {
        $path = $this->objectPath($path);
        $full = $this->root() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $dir  = dirname($full);

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException('创建归档目录失败：' . $dir, ErrorCode::INTERNAL_ERROR);
        }
        if (file_put_contents($full, $content) === false) {
            throw new ApiException('写入归档文件失败：' . $path, ErrorCode::INTERNAL_ERROR);
        }

        return ['path' => $path, 'size' => strlen($content), 'hash' => sha1($content)];
    }

    /** 把对象复制到本地另一个路径（同为本地驱动时等价于 cp，不读进内存）。 */
    public function downloadTo(string $path, string $localPath): bool
    {
        $source = $this->realFile($path);
        if ($source === null) {
            return false;
        }
        // 源与目标同一个文件时 cp 会截断自己，直接算成功
        if (realpath($localPath) === $source) {
            return true;
        }

        return @copy($source, $localPath);
    }

    public function delete(string $path): void
    {
        $real = $this->realFile($path);
        if ($real === null) {
            return;
        }
        // 不抛异常（删除本就该幂等：文件已不在也算达成），但失败必须留痕 ——
        // 静默失败的表现是「附件记录删了、磁盘不降」，而排查时没有任何线索
        if (!unlink($real)) {
            Log::warning('storage: unlink failed, file kept: ' . $real);
        }
    }

    /**
     * 把对象路径解析成盘上真实文件（不存在 / 越界返回 null）。
     *
     * realpath + 前缀围栏：前缀必须带上目录分隔符，只比 `$base` 的话同级的
     * `storage_evil/` 也会通过判定。删除与回读共用这一处，避免两条路径各写一份围栏。
     */
    private function realFile(string $path): ?string
    {
        $base = realpath($this->root());
        $real = realpath($this->root() . DIRECTORY_SEPARATOR . ltrim($path, '/\\'));
        if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return null;
        }

        return $real;
    }

    public function url(string $path): string
    {
        // URL 前缀取后台配置（upload.url_prefix），切独立域名 / CDN 时改配置即可
        $prefix = SysConfig::getString('upload.url_prefix')
            ?: (string)config('plugin.cccms.filesystem.url_prefix', '/storage');

        return rtrim($prefix, '/') . '/' . ltrim($path, '/');
    }

    private function root(): string
    {
        return public_path() . DIRECTORY_SEPARATOR . 'storage';
    }
}
