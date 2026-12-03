<?php

declare(strict_types=1);

namespace plugin\cccms\support\Media;

/**
 * ffprobe 探测：时长（秒）/ 宽 / 高。
 *
 * 只收敛这三项，是**刻意**的：它们是业务唯一稳定消费的字段（列表展示、时长校验、
 * 封面按比例）。码率 / codec / 音轨这类要等真有消费方再加 —— 一次多探一堆字段，
 * 只会让 `sys_file` 多出没人看的列。
 *
 * 探测失败统一返回全 0，不抛异常：视频可能是残缺的、可能是 ffprobe 不认识的容器，
 * 这些都不该让「上传」失败（与下沉前 `Ffmpeg::probe()` 的语义一致）。
 */

final class MediaProbe
{
    /** @var array{duration:int,width:int,height:int} */
    private const EMPTY_META = ['duration' => 0, 'width' => 0, 'height' => 0];

    /**
     * @return array{duration:int,width:int,height:int}
     */
    public static function probe(string $path): array
    {
        if (!is_file($path) || !FfmpegBinary::available()) {
            return self::EMPTY_META;
        }

        $result = MediaRunner::run([
            FfmpegBinary::ffprobe(),
            '-v', 'quiet',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $path,
        ]);

        if ($result['exit_code'] !== 0) {
            return self::EMPTY_META;
        }

        $raw = trim($result['stdout']);
        if ($raw === '') {
            return self::EMPTY_META;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return self::EMPTY_META;
        }

        $duration = 0;
        $format   = is_array($data['format'] ?? null) ? $data['format'] : [];
        if (isset($format['duration']) && is_numeric($format['duration'])) {
            $duration = (int)round((float)$format['duration']);
        }

        [$width, $height] = self::firstVideoSize(is_array($data['streams'] ?? null) ? $data['streams'] : []);

        return ['duration' => $duration, 'width' => $width, 'height' => $height];
    }

    /**
     * 取第一个**视频流**的宽高。
     *
     * 不能直接拿 `streams[0]`：带封面的 mp3、带字幕的 mkv，第 0 条流常常不是视频，
     * 宽度会读成 0。
     *
     * @param  array<int,mixed> $streams
     * @return array{0:int,1:int}
     */
    private static function firstVideoSize(array $streams): array
    {
        foreach ($streams as $stream) {
            if (!is_array($stream) || ($stream['codec_type'] ?? '') !== 'video') {
                continue;
            }

            $width  = isset($stream['width']) ? (int)$stream['width'] : 0;
            $height = isset($stream['height']) ? (int)$stream['height'] : 0;
            if ($width > 0 && $height > 0) {
                return [$width, $height];
            }
        }

        return [0, 0];
    }
}
