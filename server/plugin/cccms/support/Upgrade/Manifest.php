<?php

declare(strict_types=1);

namespace plugin\cccms\support\Upgrade;

use FilesystemIterator;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\Upgrade\Credentials;
use plugin\cccms\support\Upgrade\GitClient;
use plugin\cccms\support\Upgrade\Settings;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * 文件清单与内容摘要：决定「哪些文件参与同步」，以及「内容算不算改过」。
 *
 * 上游清单（`upstreamFiles`，以 `git ls-tree` 为准）与本地清单（`scanLocal`）必须用
 * **同一套 include / exclude 规则**，否则两边清单不等长，会把「没同步」误判成
 * 「上游新增 / 本地删除」。
 *
 * 摘要统一走 `digest()`：文本先归一化行尾（CRLF 与 LF 视为同一内容），二进制（含 NUL）
 * 原样哈希 —— 否则 Windows 上 clone 出的工作区会让全仓库显示「本地已改」。
 */
final class Manifest
{
    // ---------------------------------------------------------------------
    // 清单过滤
    // ---------------------------------------------------------------------

    /**
     * 是否被排除（仅供目录剪枝与文件判断复用）。
     *
     * 两条独立规则：密钥文件按**文件名**判定（放哪一层都必须排除，新增插件自带的
     * `.env` 同样受保护），其余按配置里的路径前缀判定（必须按目录边界匹配，
     * 避免 `server/vendor` 误伤 `server/vendor_patch.php`）。
     */
    public static function excluded(string $relative): bool
    {
        $path = trim(str_replace('\\', '/', $relative), '/');
        if ($path === '') {
            return false;
        }

        // `.env` / `.env.local` / `.env.production` 永不同步；`.env.example` 是模板（无真实值），允许同步
        $base = basename($path);
        if ($base === '.env' || str_starts_with($base, '.env.')) {
            return $base !== '.env.example';
        }

        foreach ((array)Settings::settings()['exclude'] as $prefix) {
            $prefix = trim(str_replace('\\', '/', (string)$prefix), '/');
            if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return true;
            }
        }

        return false;
    }

    /** 是否属于同步范围（未被排除，且命中 include 白名单——白名单为空即全部） */
    public static function accepts(string $relative): bool
    {
        $path = trim(str_replace('\\', '/', $relative), '/');
        if ($path === '' || self::excluded($path)) {
            return false;
        }

        $include = array_filter(array_map(
            static fn ($v): string => trim(str_replace('\\', '/', (string)$v), '/'),
            (array)Settings::settings()['include']
        ));
        if ($include === []) {
            return true;
        }

        foreach ($include as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // 哈希
    // ---------------------------------------------------------------------

    /**
     * 内容摘要。
     *
     * 文本文件先归一化行尾，避免 CRLF / LF 差异被误判成「改过」；
     * 二进制（含 NUL 字节）原样哈希 —— git 本来也不会对它们做行尾转换。
     */
    public static function digest(string $content): string
    {
        if (str_contains($content, "\0")) {
            return sha1($content);
        }

        return sha1(str_replace("\r\n", "\n", $content));
    }

    /** 文件摘要；文件不存在返回 null */
    public static function digestFile(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        $content = @file_get_contents($path);

        return $content === false ? null : self::digest($content);
    }

    /**
     * 上游当前工作区（= 目标版本）内的文件清单。
     *
     * 以 `git ls-tree` 为准（只含被跟踪的文件），再套用 include / exclude 过滤。
     *
     * @return array<string,string> 相对路径 => sha1
     */
    public static function upstreamFiles(string $repo): array
    {
        [$code, $out, $err] = GitClient::run(['ls-tree', '-r', '-z', '--name-only', 'HEAD'], $repo);
        if ($code !== 0) {
            throw new ApiException(
                '读取上游文件清单失败：' . Credentials::maskCredentials(trim($err)) . GitClient::legacyHint($err),
                ErrorCode::INTERNAL_ERROR
            );
        }

        $files = [];
        foreach (explode("\0", $out) as $relative) {
            $relative = trim($relative);
            if ($relative === '' || !self::accepts($relative)) {
                continue;
            }
            $digest = self::digestFile($repo . '/' . $relative);
            if ($digest !== null) {
                $files[$relative] = $digest;
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * 扫描本地文件（按 include / exclude 过滤，被排除的目录整体剪枝）。
     *
     * @return array<string,string> 相对路径 => sha1
     */
    public static function scanLocal(): array
    {
        $root = Settings::root();
        if (!is_dir($root)) {
            return [];
        }

        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filter    = new RecursiveCallbackFilterIterator(
            $directory,
            static function (SplFileInfo $current): bool {
                $relative = Settings::relative($current->getPathname());

                // 目录：只按排除规则剪枝（include 白名单不用于剪枝，否则根目录会被剪掉）
                if ($current->isDir()) {
                    return !self::excluded($relative);
                }

                return self::accepts($relative);
            }
        );

        $files = [];
        foreach (new RecursiveIteratorIterator($filter) as $file) {
            /** @var SplFileInfo $file */
            $digest = self::digestFile($file->getPathname());
            if ($digest !== null) {
                $files[Settings::relative($file->getPathname())] = $digest;
            }
        }
        ksort($files);

        return $files;
    }
}
