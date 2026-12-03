<?php

declare(strict_types=1);

namespace plugin\cccms\support\Upgrade;

use FilesystemIterator;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\Upgrader;
use plugin\cccms\support\Upgrade\Manifest;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * 计划的文字概括、覆盖前备份与回滚报告。
 *
 * 单独成类的原因：这些动作都以「磁盘可写」为前提，且**只在写路径**发生。
 * 把它们留在主流程里，会让「只读的 plan()」看起来也像会碰文件。
 *
 * 备份一律按**原相对路径**落到 `runtime/cccms-upgrade/backups/<时间戳>/`，
 * 回滚时整棵覆盖回去即可；报告与备份同目录，出问题能直接对照。
 */
final class Report
{
    /**
     * 用文字概括一份计划（命令输出与监控摘要共用）
     *
     * @param array<string, mixed> $plan
     */
    public static function summarizeText(array $plan): string
    {
        $summary = (array)($plan['summary'] ?? []);
        $parts   = [];

        foreach ([Upgrader::NEW, Upgrader::SAFE, Upgrader::CONFLICT, Upgrader::REMOVED, Upgrader::LOCAL, Upgrader::DELETED] as $kind) {
            $count = (int)($summary[$kind] ?? 0);
            if ($count > 0) {
                $parts[] = Upgrader::LABELS[$kind] . ' ' . $count;
            }
        }

        if ($parts === []) {
            return '已是最新（目标 ' . ($plan['ref'] ?? '') . '）';
        }

        return implode('，', $parts);
    }

    // ---------------------------------------------------------------------
    // 内部工具
    // ---------------------------------------------------------------------

    /**
     * 分类计数。
     *
     * @param  array<string,string> $items
     * @return array<string,int>
     */
    public static function summarize(array $items): array
    {
        $summary = array_fill_keys(array_keys(Upgrader::LABELS), 0);
        foreach ($items as $kind) {
            $summary[$kind] = ($summary[$kind] ?? 0) + 1;
        }

        return $summary;
    }

    /**
     * 本地独有文件（既不在上游也不在基线）。
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $remote
     * @return array<int,string>
     */
    public static function localOnly(array $remote, array $base): array
    {
        $paths = [];
        foreach (Manifest::scanLocal() as $path => $digest) {
            if (!isset($remote[$path]) && !isset($base[$path])) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * 覆盖前备份（保持相对路径，便于整棵回滚）。
     *
     * **失败必须抛异常**，不能返回 false 让调用方继续覆盖：
     * 磁盘满 / 目录不可写时，「备份没做成但文件被覆盖」= 永久丢失本地改动，
     * 而这正是升级功能承诺"可回滚"的唯一凭据。
     *
     * @return bool 是否产生了备份文件（源文件不存在时为 false，表示无需备份）
     */
    public static function backup(string $absolute, string $backupDir, string $relative): bool
    {
        if (!is_file($absolute)) {
            return false;
        }

        $target = $backupDir . '/' . $relative;
        $dir    = dirname($target);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException(
                "备份目录无法创建，已中止本次同步：{$dir}",
                ErrorCode::INTERNAL_ERROR
            );
        }

        if (!@copy($absolute, $target)) {
            throw new ApiException(
                "备份失败，已中止本次同步（未覆盖任何文件）：{$relative}",
                ErrorCode::INTERNAL_ERROR
            );
        }

        return true;
    }

    public static function copy(string $from, string $to): void
    {
        if (!is_file($from)) {
            throw new ApiException("上游文件缺失，无法写入：{$from}", ErrorCode::INTERNAL_ERROR);
        }
        @mkdir(dirname($to), 0755, true);
        if (!@copy($from, $to)) {
            throw new ApiException("写入失败：{$to}", ErrorCode::INTERNAL_ERROR);
        }
    }

    /**
     * 写一份人可读的报告到备份目录，方便回看与回滚
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $skipped
     * @param list<int|string> $skipped
     */
    public static function writeReport(
        string $backupDir,
        array $plan,
        int $written,
        int $removed,
        int $backed,
        array $skipped
    ): string {
        if ($written === 0 && $removed === 0) {
            return '';
        }

        @mkdir($backupDir, 0755, true);
        $file = $backupDir . '/report.txt';

        $lines = [
            'CCCMS 上游同步报告',
            '时间：' . date('Y-m-d H:i:s'),
            '同步源：' . (string)($plan['source']['label'] ?? $plan['source_key'] ?? ''),
            '目标版本：' . ($plan['ref'] ?? '') . ' @ ' . ($plan['commit'] ?? ''),
            '原基线：' . ($plan['base'] ?? ''),
            '写入 / 覆盖：' . $written . '，删除：' . $removed . '，备份：' . $backed,
            '',
            '文件清单：',
        ];

        foreach ((array)($plan['items'] ?? []) as $path => $kind) {
            if ($kind === Upgrader::SAME || $kind === Upgrader::LOCAL) {
                continue;
            }
            $mark = in_array($path, $skipped, true) ? '（跳过）' : '';
            $lines[] = sprintf('  [%s] %s %s', $kind, $path, $mark);
        }

        $lines[] = '';
        $lines[] = '回滚方式：把本目录下的文件按相对路径覆盖回项目根即可。';

        file_put_contents($file, implode(PHP_EOL, $lines));

        return $file;
    }

    /** 递归删除目录（清缓存用）。Windows 下 git 的对象文件是只读的，删除前先去掉只读位 */
    public static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            /** @var SplFileInfo $item */
            $path = $item->getPathname();
            if ($item->isDir()) {
                @rmdir($path);
                continue;
            }

            @chmod($path, 0644);
            @unlink($path);
        }

        @rmdir($dir);
    }
}
