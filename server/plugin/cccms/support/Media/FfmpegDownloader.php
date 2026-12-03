<?php

declare(strict_types=1);

namespace plugin\cccms\support\Media;

use RuntimeException;
use Throwable;

/**
 * ffmpeg / ffprobe 的按需下载器。
 *
 * 二进制不进 git：换机器 / 重新 clone 后首次用到才拉一次，落盘到 bin/ 长期复用。
 * 默认镜像是 npmmirror 同步的 ffmpeg-static b6.1.1（国内直连、单文件、无需解压）；
 * 可用 CCCMS_FFMPEG_MIRROR 指向任意镜像，模板支持 {name} / {platform} / {ext}。
 * 下载失败只告警并回退 PATH，不阻断任何上传（媒体能力本来就是可降级的增强项）。
 */
final class FfmpegDownloader
{
    private const DEFAULT_MIRROR = 'https://cdn.npmmirror.com/binaries/ffmpeg-static/b6.1.1/{name}-{platform}';

    /** 进程内尝试记录：下载失败不反复重试同一个文件 */
    private static array $attempted = [];

    public static function ensure(string $name): bool
    {
        if (!in_array($name, ['ffmpeg', 'ffprobe'], true)) {
            return false;
        }

        $target = FfmpegBinary::bundledPath($name);
        clearstatcache(true, $target);
        if (is_file($target) && filesize($target) > 0) {
            return self::$attempted[$name] = true;
        }
        if (array_key_exists($name, self::$attempted)) {
            return self::$attempted[$name];
        }

        // 先占位，避免镜像回调意外重入导致重复下载
        self::$attempted[$name] = false;

        $settings = config('plugin.cccms.media.download', []);
        if (!is_array($settings) || !($settings['enabled'] ?? true)) {
            return false;
        }

        $url = self::url($settings, $name);
        if ($url === null) {
            return false;
        }

        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::warn('[cccms] ffmpeg 镜像目录无法创建：' . $dir);
            return false;
        }
        if (!is_writable($dir)) {
            self::warn('[cccms] ffmpeg 镜像目录不可写：' . $dir);
            return false;
        }

        $tmp      = $dir . '/.' . basename($target) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $caBundle = self::caBundle($settings);
        try {
            $size = self::fetch(
                $url,
                $tmp,
                (int)($settings['timeout'] ?? 300),
                (int)($settings['max_size'] ?? 209715200),
                $caBundle
            );
            // 镜像挂了常返回 HTML 错误页，光看 HTTP 200 不够：校验体积 + 可执行文件格式
            if ($size < 1048576 || !self::validBinary($tmp)) {
                throw new RuntimeException('镜像返回的内容不是可执行文件（' . $size . ' bytes）');
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($tmp, 0755);
            }
            if (!@rename($tmp, $target)) {
                throw new RuntimeException('落盘失败：' . $target);
            }
            clearstatcache(true, $target);

            return self::$attempted[$name] = true;
        } catch (Throwable $e) {
            @unlink($tmp);
            self::warn('[cccms] ffmpeg 镜像下载失败（' . $name . '）：' . $e->getMessage());

            return false;
        }
    }

    /**
     * 告警：装了 webman 就写进它的日志，未装 vendor / CLI 单测时退到 error_log。
     * 用字符串类名动态调用，避免本文件硬依赖 vendor 里的 support\Log 门面。
     */
    private static function warn(string $message): void
    {
        $class = 'support\\Log';
        if (class_exists($class) && method_exists($class, 'warning')) {
            call_user_func([$class, 'warning'], $message);
            return;
        }
        error_log($message);
    }

    /** CA 包：下载的是可执行文件，必须校验 TLS，不能为了省事关掉 verify */
    private static function caBundle(array $settings): ?string
    {
        $candidates = [
            $settings['ca_bundle'] ?? null,
            getenv('CCCMS_CA_BUNDLE'),
            getenv('SSL_CERT_FILE'),
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '' && is_file(trim($candidate))) {
                return trim($candidate);
            }
        }

        // Windows 上 php.ini 常没配 curl.cainfo：借用 Git 自带的 CA 包
        if (PHP_OS_FAMILY === 'Windows') {
            foreach ([
                'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt',
                'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
            ] as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private static function url(array $settings, string $name): ?string
    {
        $mirror = trim((string)($settings['mirror'] ?? self::DEFAULT_MIRROR));
        if ($mirror === '') {
            return null;
        }

        $url = str_replace(
            ['{name}', '{platform}', '{ext}'],
            [$name, self::platform(), PHP_OS_FAMILY === 'Windows' ? '.exe' : ''],
            $mirror
        );

        return preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    private static function platform(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return 'win32-x64';
        }

        $machine = strtolower(php_uname('m'));
        if (in_array($machine, ['aarch64', 'arm64'], true)) {
            return 'linux-arm64';
        }
        if (str_contains($machine, 'arm')) {
            return 'linux-arm';
        }

        return 'linux-x64';
    }

    private static function fetch(string $url, string $tmp, int $timeout, int $maxBytes, ?string $caBundle): int
    {
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            throw new RuntimeException('临时文件无法写入：' . $tmp);
        }
        $timeout = max(30, min(900, $timeout));
        $written = 0;

        try {
            if (function_exists('curl_init')) {
                self::fetchWithCurl($url, $out, $timeout, $maxBytes, $written, $caBundle);
            } else {
                self::fetchWithStream($url, $out, $timeout, $maxBytes, $written, $caBundle);
            }
        } finally {
            fclose($out);
        }

        return $written;
    }

    /** @param resource $out */
    private static function fetchWithCurl(string $url, $out, int $timeout, int $maxBytes, int &$written, ?string $caBundle): void
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl 初始化失败');
        }
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'cccms-ffmpeg-downloader/1.0',
            CURLOPT_WRITEFUNCTION  => static function ($curl, string $chunk) use ($out, $maxBytes, &$written): int {
                unset($curl); // 回调签名要求，这里用不到
                $len = strlen($chunk);
                if ($written + $len > $maxBytes) {
                    return 0; // curl 以 CURLE_WRITE_ERROR 中止
                }
                $w = fwrite($out, $chunk);
                if ($w === false || $w !== $len) {
                    return 0;
                }
                $written += $w;
                return $len;
            },
        ]);
        if ($caBundle !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        }
        $ok     = curl_exec($ch);
        $error  = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // PHP 8 起 curl 句柄随对象销毁自动释放，无需 curl_close（新版已标记弃用）

        if ($ok === false || $error !== '' || $status < 200 || $status >= 300) {
            throw new RuntimeException('下载失败（HTTP ' . $status . '）：' . $error);
        }
    }

    /** @param resource $out */
    private static function fetchWithStream(string $url, $out, int $timeout, int $maxBytes, int &$written, ?string $caBundle): void
    {
        $options = ['http' => [
            'timeout'         => $timeout,
            'follow_location' => 1,
            'max_redirects'   => 3,
            'header'          => "User-Agent: cccms-ffmpeg-downloader/1.0\r\n",
        ]];
        if ($caBundle !== null) {
            $options['ssl'] = [
                'cafile'           => $caBundle,
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ];
        }
        $context = stream_context_create($options);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            throw new RuntimeException('无法打开镜像地址：' . $url);
        }

        try {
            while (!feof($in)) {
                $chunk = fread($in, 1 << 20);
                if ($chunk === false) {
                    throw new RuntimeException('读取镜像响应失败');
                }
                if ($chunk === '') {
                    break;
                }
                $len = strlen($chunk);
                if ($written + $len > $maxBytes) {
                    throw new RuntimeException('下载内容超过大小上限');
                }
                $w = fwrite($out, $chunk);
                if ($w === false || $w !== $len) {
                    throw new RuntimeException('写入临时文件失败');
                }
                $written += $w;
            }
        } finally {
            fclose($in);
        }
    }

    private static function validBinary(string $file): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return @file_get_contents($file, false, null, 0, 2) === 'MZ';
        }

        return @file_get_contents($file, false, null, 0, 4) === "\x7fELF";
    }
}
