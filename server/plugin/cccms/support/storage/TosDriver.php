<?php

declare(strict_types=1);

namespace plugin\cccms\support\storage;

use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\SysConfig;
use plugin\cccms\support\AwsSignatureV4;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Webman\Http\UploadFile;

/**
 * TOS 对象存储 驱动（S3 兼容协议）。
 *
 * 与阿里云 OSS / 腾讯云 COS / 七牛云并列，作为「系统设置 → 配置管理 → 上传」里的
 * 一个存储驱动；凭证统一在上传分组维护（`sys_config.upload.tos_*`，密钥类项加密存库）。
 * 视频源文件存储也复用同一份 `upload.tos_*`，不再单独声明。
 *
 * 鉴权走标准 AWS SigV4（`service=s3`，S3 兼容端点 tos-s3-<region>.volces.com 签名），由 {@see AwsSignatureV4} 计算，HTTP 收发用 Guzzle，
 * 因此**无需安装任何云厂商 SDK**（与本地驱动一样零额外依赖）。
 *
 * - 上传：`putObject` 把文件 PUT 到 TOS 对象（key 随机化，不用原始文件名）；
 * - 回读：`url(key)` 在桶公读时直接拼域名，私读时生成 1 小时预签名 URL。
 */
final class TosDriver extends StorageDriver
{
    /** 需解密的字段（后台以 `enc:` + Cipher 密文存储） */
    private const SECRET_KEYS = ['secret_key'];

    /** 单文件上限（字节）：超过走分片，这里只做简单上传，先卡 200MB */
    private const MAX_BYTES = 200 * 1024 * 1024;

    /** 预签名 URL 有效期（秒）：私读桶访问用，1 小时余量足够页面预览 */
    private const PRESIGN_EXPIRES = 3600;

    public function upload(UploadFile $file, ?int $maxBytes = null): array
    {
        [$ext, $size, $mime] = $this->validate($file, $maxBytes);

        $path = $this->objectName($ext);
        $local = (string)$file->getPathname();
        $hash = sha1_file($local) ?: '';

        // 流式上传：分片合并后的文件可达 upload.chunk_max_size（默认 2GB），
        // `file_get_contents()` 会把它整个读进 worker 内存，一个请求就能打爆进程。
        // Guzzle 的 body 支持 stream resource，签名用 UNSIGNED-PAYLOAD 不需要预读全文。
        $stream = @fopen($local, 'rb');
        if ($stream === false) {
            throw new ApiException('无法读取待上传的临时文件', ErrorCode::INTERNAL_ERROR);
        }

        try {
            $this->putObject($path, $stream, $this->contentType($ext, $mime), $size);
        } finally {
            // Guzzle 可能已经把 stream 包成 StreamInterface 并在释放时 close 掉，
            // 无条件 fclose 会抛「supplied resource is not a valid stream resource」
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }

        return $this->result($file, $path, $ext, $size, $hash, $mime);
    }

    public function put(string $content, string $path): array
    {
        $path = $this->objectPath($path);
        // Content-Type 按扩展名推断，不能一律 octet-stream：封面 / 缩略图是要被 <img> 直接
        // 加载的，桶里存成 octet-stream 时部分浏览器（配合 nosniff）会拒绝渲染
        $this->putObject($path, $content, $this->contentType(pathinfo($path, PATHINFO_EXTENSION), ''), strlen($content));

        return ['path' => $path, 'size' => strlen($content), 'hash' => sha1($content)];
    }

    public function delete(string $path): void
    {
        $cred = $this->credential();
        $host = self::host($cred);
        $uri  = 'https://' . $host . '/' . ltrim($path, '/');
        $amzDate = self::amzDate();
        $payloadHash = hash('sha256', '');

        $headers = [
            'host'                 => $host,
            'x-amz-date'           => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
        ];
        $auth = AwsSignatureV4::authorizationHeader(
            $cred['ak'], $cred['sk'], preg_replace('/^tos-/', '', $cred['region']), 's3', $amzDate,
            'DELETE', '/' . ltrim($path, '/'), '', $headers, $payloadHash
        );
        $headers['Authorization'] = $auth;

        $client = new Client(['timeout' => 60, 'verify' => self::verifyCa()]);
        try {
            $client->request('DELETE', $uri, ['headers' => $headers, 'expect' => false]);
        } catch (RequestException $e) {
            $detail = $e->getResponse() !== null ? (string)$e->getResponse()->getBody() : $e->getMessage();
            throw new ApiException('TOS删除失败：' . $detail, ErrorCode::UPSTREAM_ERROR);
        }
    }

    /**
     * 从 TOS 读回对象到本地文件（Guzzle `sink` 流式写盘，不经过内存）。
     *
     * 存量附件回填、转码都要在「上传之后」重新拿到源文件：本地驱动能直接给盘上路径，
     * TOS 只能签一次 GET 再下载。200MB 视频也走流式，不会把 worker 内存吃满。
     */
    public function downloadTo(string $path, string $localPath): bool
    {
        $cred    = $this->credential();
        $host    = self::host($cred);
        $uri     = 'https://' . $host . '/' . ltrim($path, '/');
        $amzDate = self::amzDate();
        // GET 没有请求体，用空串哈希（与 delete 同口径）
        $payloadHash = hash('sha256', '');

        $headers = [
            'host'                 => $host,
            'x-amz-date'           => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
        ];
        $headers['Authorization'] = AwsSignatureV4::authorizationHeader(
            $cred['ak'], $cred['sk'], preg_replace('/^tos-/', '', $cred['region']), 's3', $amzDate,
            'GET', '/' . ltrim($path, '/'), '', $headers, $payloadHash
        );

        $handle = @fopen($localPath, 'wb');
        if ($handle === false) {
            throw new ApiException('无法写入本地临时文件：' . $localPath, ErrorCode::INTERNAL_ERROR);
        }

        try {
            $client = new Client(['timeout' => 600, 'verify' => self::verifyCa()]);
            $client->request('GET', $uri, ['headers' => $headers, 'sink' => $handle, 'expect' => false]);
        } catch (RequestException $e) {
            $detail = $e->getResponse() !== null ? (string)$e->getResponse()->getBody() : $e->getMessage();
            throw new ApiException('TOS读取失败：' . $detail, ErrorCode::UPSTREAM_ERROR);
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }

        return is_file($localPath) && (int)@filesize($localPath) > 0;
    }

    public function url(string $path): string
    {
        $cred = $this->credential();
        $base = self::objectBase($cred) . '/' . ltrim($path, '/');

        if ($cred['public']) {
            return $base;
        }

        // 私读桶：生成带 X-Amz-* 预签名 query 的临时 URL
        $host = self::host($cred);
        $amzDate = self::amzDate();
        $query = AwsSignatureV4::presignQuery(
            $cred['ak'], $cred['sk'], preg_replace('/^tos-/', '', $cred['region']), 's3', $amzDate,
            $host, '/' . ltrim($path, '/'), '', 'UNSIGNED-PAYLOAD', (string)self::PRESIGN_EXPIRES
        );

        return $base . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** 把对象 PUT 到 TOS（视频/封面/任意内容通用）。 */
    /** @param string|resource $body */
    private function putObject(string $key, mixed $body, string $contentType, int $size): void
    {
        if ($size > self::MAX_BYTES) {
            throw new ApiException('TOS单文件上传上限 ' . (int)(self::MAX_BYTES / 1048576) . 'MB，更大的文件请走分片上传', ErrorCode::PARAM_INVALID);
        }

        $cred  = $this->credential();
        $host  = self::host($cred);
        $uri   = 'https://' . $host . '/' . ltrim($key, '/');
        $amzDate = self::amzDate();
        // x-amz-content-sha256 用 UNSIGNED-PAYLOAD（与 presign 同口径），签名不绑定请求体哈希
        $payloadHash = 'UNSIGNED-PAYLOAD';

        $headers = [
            'host'                 => $host,
            'x-amz-date'           => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
            'content-type'         => $contentType,
        ];
        $auth = AwsSignatureV4::authorizationHeader(
            $cred['ak'], $cred['sk'], preg_replace('/^tos-/', '', $cred['region']), 's3', $amzDate,
            'PUT', '/' . ltrim($key, '/'), '', $headers, $payloadHash
        );
        $headers['Authorization'] = $auth;

        $client = new Client(['timeout' => 300, 'verify' => self::verifyCa()]);
        try {
            $client->request('PUT', $uri, ['headers' => $headers, 'body' => $body, 'expect' => false]);
        } catch (RequestException $e) {
            $detail = $e->getResponse() !== null ? (string)$e->getResponse()->getBody() : $e->getMessage();
            throw new ApiException('TOS上传失败：' . $detail, ErrorCode::UPSTREAM_ERROR);
        }
    }

    /** 取TOS凭证：只从 sys_config 读，缺失即报错。 */
    private function credential(): array
    {
        $ak       = trim((string)SysConfig::getString('upload.tos_access_key_id'));
        $sk       = SysConfig::getSecret('upload.tos_secret_key');
        $bucket   = trim((string)SysConfig::getString('upload.tos_bucket'));
        $endpoint = trim((string)SysConfig::getString('upload.tos_endpoint'));
        $region   = trim((string)SysConfig::getString('upload.tos_region'));
        $domain   = trim((string)SysConfig::getString('upload.tos_domain'));
        $public   = SysConfig::getBool('upload.tos_public_read');

        if ($ak === '' || $sk === '' || $bucket === '' || $endpoint === '' || $region === '') {
            throw new ApiException(
                'TOS对象存储未配置（请在「系统设置 → 配置管理 → 上传 → TOS 对象存储」填写 AccessKey / SecretKey / Bucket / Endpoint / Region）',
                ErrorCode::INTERNAL_ERROR
            );
        }

        // 原生端点 tos-xxx.volces.com 不认 AWS SigV4，S3 兼容要走 tos-s3-xxx.volces.com：
        // 填的是原生端点时自动补 -s3-；直接填 S3 端点或自定义域名则原样保留。
        if (strpos($endpoint, '-s3-') === false && preg_match('/^tos-[a-z0-9-]+\.volces\.com$/i', $endpoint) === 1) {
            $endpoint = (string)preg_replace('/^tos-/', 'tos-s3-', $endpoint);
        }

        return [
            'ak'       => $ak,
            'sk'       => $sk,
            'bucket'   => $bucket,
            'endpoint' => $endpoint,
            'region'   => $region,
            'domain'   => $domain,
            'public'   => $public,
        ];
    }

    /** 对象访问 Host：自定义域名优先，否则虚拟主机风格 bucket.endpoint */
    private static function host(array $cred): string
    {
        return $cred['domain'] !== ''
            ? $cred['domain']
            : $cred['bucket'] . '.' . $cred['endpoint'];
    }

    /** 完整对象 URL（虚拟主机风格），不含协议 */
    private static function objectBase(array $cred): string
    {
        return 'https://' . self::host($cred);
    }

    /** 扩展名不可识别时，用服务端探测到的 MIME 兜底 Content-Type */
    private function contentType(string $ext, string $mime): string
    {
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
            'pdf' => 'application/pdf',
            // 视频：Content-Type 不对，部分浏览器的 <video> 会拒绝播放（不是下载而是直接黑屏）
            'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'm4v' => 'video/x-m4v',
            'webm' => 'video/webm', 'flv' => 'video/x-flv', 'mkv' => 'video/x-matroska',
            'avi' => 'video/x-msvideo',
            'mp3' => 'audio/mpeg', 'zip' => 'application/zip',
        ];

        return $map[$ext] ?? ($mime !== '' ? $mime : 'application/octet-stream');
    }

    /**
     * Guzzle 的 verify 参数：显式指定 CA 证书包，避免 Windows 上依赖 php.ini 的
     * curl.cainfo 缺失导致 errno=60；找不到则用 Guzzle 默认校验。
     */
    private static function verifyCa(): bool|string
    {
        $ca = self::caBundle();

        return $ca !== '' ? $ca : true;
    }

    /**
     * 定位本机可用的 CA 证书包；都不存在则返回空串（交给 Guzzle 默认校验）。
     *
     * 顺序：`CCCMS_CA_BUNDLE` / `SSL_CERT_FILE` → OpenSSL 默认位置 →
     * php.ini 的 `curl.cainfo` / `openssl.cafile`。
     *
     * 为什么要有 env 通道：CA 包是**机器本地路径**（见 `db/config.php` 的
     * 「什么不放 sys_config」清单，与 ffmpeg/ffprobe 同一档），写进库会随备份漂到
     * 别的机器；而 Windows 的 php.ini 常常没配 `curl.cainfo`，表现就是所有上传报
     * `cURL error 60: SSL certificate problem`。给一个 env 就能原地修，
     * 既不用改 php.ini 也不用重启 worker。
     */
    private static function caBundle(): string
    {
        $candidates = [];

        foreach (['CCCMS_CA_BUNDLE', 'SSL_CERT_FILE'] as $env) {
            $value = getenv($env);
            if (is_string($value) && trim($value) !== '') {
                $candidates[] = trim($value);
            }
        }

        $locs = @openssl_get_cert_locations();
        if (isset($locs['default_cert_file'])) {
            $candidates[] = $locs['default_cert_file'];
        }
        foreach ([ini_get('curl.cainfo'), ini_get('openssl.cafile')] as $ini) {
            if (is_string($ini) && $ini !== '') {
                $candidates[] = $ini;
            }
        }
        foreach ($candidates as $c) {
            if (is_file($c)) {
                return $c;
            }
        }

        return '';
    }

    private static function amzDate(): string
    {
        return gmdate('Ymd\THis\Z');
    }
}
