<?php

declare(strict_types=1);

namespace plugin\cccms\support\Upgrade;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\Upgrade\Settings;

/**
 * 基线的读写（`runtime/cccms-upgrade/state.json`）。
 *
 * 基线是**内容哈希**而不是某个源的提交：换源不需要重建基线，重新初始化才会。
 * 状态文件缺失 / 损坏一律当成「尚未初始化」（返回空数组），不能抛异常 ——
 * 页面靠 `initialized()` 渲染引导，抛错会让升级页直接白屏。
 */
final class StateStore
{
    // ---------------------------------------------------------------------
    // 基线状态
    // ---------------------------------------------------------------------

    /**
     * 读取基线状态。
     *
     * 基线是**内容哈希**，与源无关：换源不需要重建基线。
     *
     * @return array<string,mixed> 空数组代表尚未初始化
     */
    public static function state(): array
    {
        $file = Settings::stateFile();
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string)file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /**
     * 原子写入状态文件。
     *
     * 裸 `file_put_contents` 有两个真实故障：进程被杀时留下半截 JSON（下次读成「未初始化」，
     * 基线直接归零），以及两个 worker 同时写互相截断。这里用「临时文件 + rename」
     * 保证读者要么看到旧内容要么看到新内容，并用 `flock` 串行化写者。
     *
     * @param array<string, mixed> $state
     */
    public static function saveState(array $state): void
    {
        $file = Settings::stateFile();
        $dir  = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException("升级状态目录无法创建：{$dir}", ErrorCode::INTERNAL_ERROR);
        }

        $json = (string)json_encode(
            $state,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        $tmp = $file . '.' . getmypid() . '.tmp';
        $fp  = @fopen($tmp, 'wb');
        if ($fp === false) {
            throw new ApiException("升级状态文件无法写入：{$tmp}", ErrorCode::INTERNAL_ERROR);
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                throw new ApiException('升级状态文件加锁失败', ErrorCode::INTERNAL_ERROR);
            }
            if (fwrite($fp, $json) === false) {
                throw new ApiException('升级状态文件写入失败', ErrorCode::INTERNAL_ERROR);
            }
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }

        // rename 在同一分区是原子的：读者不会读到半截文件
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            throw new ApiException('升级状态文件替换失败（磁盘满或权限不足）', ErrorCode::INTERNAL_ERROR);
        }
    }

    public static function initialized(): bool
    {
        return self::state() !== [];
    }

    /**
     * 当前版本信息（界面顶部展示）
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        $state = self::state();

        return [
            'initialized' => $state !== [],
            'base'        => (string)($state['base'] ?? ''),
            'commit'      => (string)($state['base_commit'] ?? ''),
            'synced_at'   => (string)($state['synced_at'] ?? ''),
            'files'       => count((array)($state['files'] ?? [])),
        ];
    }
}
