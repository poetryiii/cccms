<?php

declare(strict_types=1);

namespace plugin\cccms\support\storage;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\SysConfig;
use Webman\Http\UploadFile;

/**
 * 七牛云 Kodo 驱动。
 *
 * 依赖（按需安装）：composer require qiniu/php-sdk
 *
 * 凭证统一在后台「系统设置 → 配置管理 → 上传」维护（sys_config.upload.qiniu_*），
 * 密钥类项以密文存库，读取时自动解密。
 */
final class QiniuDriver extends StorageDriver
{
    /** 需解密的字段（后台以 `enc:` + Cipher 密文存储） */
    private const SECRET_KEYS = ['secret_key'];

    /**
     * SDK 客户端缓存。
     *
     * `StorageManager::driver()` 按名字复用驱动实例，所以这些对象在**同一个进程内**也是复用的：
     * 一次请求里传 20 个附件，原本要 new 20 次 `Auth` + 20 次 `UploadManager`
     * （每次还要读一遍 `sys_config` 并解密 secret）。
     *
     * 上传凭证（`uploadToken()`）**不缓存**：它有有效期，缓存等于自己造一个过期问题。
     */
    private ?\Qiniu\Auth $authClient = null;

    private ?\Qiniu\Storage\UploadManager $uploader = null;

    private ?\Qiniu\Storage\BucketManager $bucketClient = null;

    public function upload(UploadFile $file, ?int $maxBytes = null): array
    {
        [$ext, $size, $mime] = $this->validate($file, $maxBytes);

        $path = $this->objectName($ext);
        $local = (string)$file->getPathname();
        $hash = sha1_file($local) ?: '';

        [, $err] = $this->uploadManager()->putFile($this->uploadToken(), $path, $local);
        if ($err !== null) {
            throw new ApiException('七牛上传失败：' . (is_object($err) && method_exists($err, 'message') ? $err->message() : (string)$err), ErrorCode::INTERNAL_ERROR);
        }

        return $this->result($file, $path, $ext, $size, $hash, $mime);
    }

    public function put(string $content, string $path): array
    {
        $path = $this->objectPath($path);
        [, $err] = $this->uploadManager()->put($this->uploadToken(), $path, $content);
        if ($err !== null) {
            throw new ApiException('七牛上传失败：' . (is_object($err) && method_exists($err, 'message') ? $err->message() : (string)$err), ErrorCode::INTERNAL_ERROR);
        }

        return ['path' => $path, 'size' => strlen($content), 'hash' => sha1($content)];
    }

    public function delete(string $path): void
    {
        [, $err] = $this->bucketManager()->delete($this->cfg('bucket'), $path);
        if ($err !== null) {
            throw new ApiException('七牛删除失败：' . (is_object($err) && method_exists($err, 'message') ? $err->message() : (string)$err), ErrorCode::INTERNAL_ERROR);
        }
    }

    public function url(string $path): string
    {
        $domain = rtrim($this->cfg('domain'), '/');
        return $domain . '/' . ltrim($path, '/');
    }

    private function auth(): \Qiniu\Auth
    {
        if ($this->authClient !== null) {
            return $this->authClient;
        }

        if (!class_exists(\Qiniu\Auth::class)) {
            throw new ApiException('未安装七牛 SDK：composer require qiniu/php-sdk', ErrorCode::INTERNAL_ERROR);
        }
        $ak = $this->cfg('access_key');
        $sk = $this->cfg('secret_key');
        if ($ak === '' || $sk === '' || $this->cfg('bucket') === '' || $this->cfg('domain') === '') {
            throw new ApiException('七牛配置不完整（access_key / secret_key / bucket / domain）', ErrorCode::INTERNAL_ERROR);
        }

        return $this->authClient = new \Qiniu\Auth($ak, $sk);
    }

    private function uploadToken(): string
    {
        return $this->auth()->uploadToken($this->cfg('bucket'));
    }

    private function uploadManager(): \Qiniu\Storage\UploadManager
    {
        return $this->uploader ??= new \Qiniu\Storage\UploadManager();
    }

    private function bucketManager(): \Qiniu\Storage\BucketManager
    {
        return $this->bucketClient ??= new \Qiniu\Storage\BucketManager($this->auth(), new \Qiniu\Config());
    }

    private function cfg(string $key): string
    {
        $name = 'upload.qiniu_' . $key;

        return in_array($key, self::SECRET_KEYS, true)
            ? SysConfig::getSecret($name)
            : SysConfig::getString($name);
    }
}
