<?php

declare(strict_types=1);

namespace plugin\cccms\support\Media;

/**
 * 媒体处理门面（基座能力）：ffmpeg / ffprobe 的唯一入口。
 *
 * ## 为什么这个能力在 cccms，而不在业务插件
 *
 * ffmpeg 是**平台能力**：附件库要封面和时长，业务插件要封面，将来缩略图 / 转码 / 水印
 * 也都落在附件链路上。让它长在业务插件里，等于 cccms 要反过来 `use` 业务插件 ——
 * 依赖方向反了，业务插件一旦不可用，基座的附件能力跟着挂。
 *
 * ## 迁移自哪里
 *
 * 原媒体处理实现（含它踩过的坑）整体搬到这里：
 *   - 二进制定位与「能不能执行」的判定 → `FfmpegBinary`
 *   - 传参方式从 `shell_exec` 拼字符串改成 `proc_open` 数组 argv → `MediaRunner`
 *   - ffprobe 的 JSON 解析 → `MediaProbe`
 * 行为与下沉前**逐字等价**（探不到 0、截不到 false、都不阻断上传），
 * 只是位置从业务插件挪到基座，调用方改成 `use` 这里。
 *
 * 未来会在这里长出 `thumbnail()` / `transcode()` / `watermark()`，所以对外只暴露门面方法，
 * 内部实现怎么拆不承诺。
 */

final class MediaProcessor
{
    /**
     * 需要探测 / 截帧的视频容器。
     *
     * 单一来源：附件库的 `is_video`、上传时的探帧判定、`decorate()` 的封面补全都读这里。
     * 漏一个扩展名的表现是「传了 mov 却没封面」，比报错更难发现。
     */
    public const VIDEO_EXT = ['mp4', 'mov', 'm4v', 'webm', 'flv', 'mkv', 'avi'];

    /** 媒体能力是否可用（总开关 + 二进制可执行 + proc_open 未被禁用） */
    public static function available(): bool
    {
        return FfmpegBinary::available();
    }

    /** 该扩展名是否属于视频（大小写 / 前导点都容忍：调用方来源五花八门） */
    public static function isVideo(string $ext): bool
    {
        return in_array(strtolower(ltrim(trim($ext), '.')), self::VIDEO_EXT, true);
    }

    /**
     * 测试注入二进制路径（`null` 恢复默认解析）。
     *
     * 生产不该调用：路径的唯一来源是 env / `config/media.php`。
     */
    public static function setBinaries(?string $ffmpeg, ?string $ffprobe): void
    {
        FfmpegBinary::setBinaries($ffmpeg, $ffprobe);
    }

    /**
     * 探测视频时长 / 宽 / 高（失败返回全 0，不抛）。
     *
     * @return array{duration:int,width:int,height:int}
     */
    public static function probe(string $path): array
    {
        return MediaProbe::probe($path);
    }

    /**
     * 截取首帧封面到 `$dest`（jpg）。
     *
     * 取视频最开始的那一帧 —— 不是「第 1 秒」：短视频（≤1s）取第 1 秒会得到空文件，
     * 而首帧一定存在。宽度按配置缩放（默认 0 = 保持原始尺寸）。
     *
     * @return bool 成功落盘返回 true
     */
    public static function captureCover(string $source, string $dest): bool
    {
        if (!is_file($source) || !FfmpegBinary::available()) {
            return false;
        }

        $argv = [
            FfmpegBinary::ffmpeg(),
            '-y',
            '-i', $source,
            '-vframes', '1',
            '-q:v', (string)(int)config('plugin.cccms.media.cover.quality', 2),
        ];

        $width = (int)config('plugin.cccms.media.cover.width', 0);
        if ($width > 0) {
            // -2 保证高度是偶数（h264 对奇数高度会报错，虽然封面是 jpg，但口径统一更好维护）
            $argv[] = '-vf';
            $argv[] = 'scale=' . $width . ':-2';
        }

        $argv[] = '-f';
        $argv[] = 'image2';
        $argv[] = $dest;

        MediaRunner::run($argv);

        return is_file($dest) && (int)@filesize($dest) > 0;
    }

    /**
     * 按固定宽高生成一张「铺满」的封面图（等比放大 + 居中裁剪）。
     *
     * 为什么需要它：业务侧对竖版视频封面校验宽高比（9:16），而自动截帧出来的封面
     * 是视频原始尺寸 —— 视频只要是 3:4、1:1 或带黑边，截帧封面就不合规，
     * 建单元能过、改/提审时被整单拒绝（`40000 竖版视频封面图片尺寸不符合要求`）。
     * 这里把首帧统一成目标尺寸，交给业务侧就不再有比例问题。
     *
     * 用「放大后裁剪」而不是「补边」：竖版视频与 9:16 的差异通常只有几个百分点，
     * 裁剪几乎无感；补边会在两侧留黑条，人工核对时反而不友好。
     *
     * `$source` 可以是图片，也可以直接是视频（`-frames:v 1` 取首帧），
     * 省掉「先截帧再缩放」的中间文件。
     *
     * @return bool 成功落盘返回 true（ffmpeg 不可用时返回 false，调用方自行降级）
     */
    public static function coverFit(string $source, string $dest, int $width, int $height): bool
    {
        if ($width <= 0 || $height <= 0 || !is_file($source) || !FfmpegBinary::available()) {
            return false;
        }

        $argv = [
            FfmpegBinary::ffmpeg(),
            '-y',
            '-i', $source,
            // 视频源只取第一帧；图片源多帧（gif）同理
            '-frames:v', '1',
            '-vf', sprintf(
                'scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d',
                $width,
                $height,
                $width,
                $height
            ),
            '-q:v', (string)(int)config('plugin.cccms.media.cover.quality', 2),
            $dest,
        ];

        MediaRunner::run($argv);

        return is_file($dest) && (int)@filesize($dest) > 0;
    }

    /**
     * 生成图片缩略图到 `$dest`（宽度按配置，高度等比）。
     *
     * **只缩不放**：调用方应先用 `probe()` 拿到源宽，超过 `thumbnail.max_width` 才调用。
     * 这里不再探一次宽度 —— 每张图多跑一次 ffprobe 就是白花一倍时间。
     *
     * 输出格式由 `$dest` 的扩展名决定，调用方按源类型选：
     *   - jpg/jpeg 源 → `.jpg`（有损、体积小，照片类主力）
     *   - png/gif/webp 源 → `.png`（**保住透明通道**：转 jpg 会把透明区压成黑块）
     *
     * @return bool 成功落盘返回 true
     */
    public static function thumbnail(string $source, string $dest): bool
    {
        $maxWidth = (int)config('plugin.cccms.media.thumbnail.max_width', 320);
        if ($maxWidth <= 0 || !is_file($source) || !FfmpegBinary::available()) {
            return false;
        }

        $argv = [
            FfmpegBinary::ffmpeg(),
            '-y',
            '-i', $source,
            // gif 是多帧：只取第一帧，否则会生成一张"动图缩略图"（体积反而更大）
            '-frames:v', '1',
            '-vf', 'scale=' . $maxWidth . ':-2',
        ];

        // png 的 -q:v 语义是压缩级别（0-9，与 jpg 的"质量"相反），不加更省心
        if (preg_match('/\.jpe?g$/i', $dest) === 1) {
            $argv[] = '-q:v';
            $argv[] = (string)(int)config('plugin.cccms.media.thumbnail.quality', 3);
        }

        $argv[] = $dest;

        MediaRunner::run($argv);

        return is_file($dest) && (int)@filesize($dest) > 0;
    }
}
