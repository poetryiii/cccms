<?php

declare(strict_types=1);

use plugin\cccms\support\Media\FfmpegBinary;
use plugin\cccms\support\Media\MediaChecker;
use plugin\cccms\support\Media\MediaProcessor;
use plugin\cccms\support\Media\MediaRunner;

/**
 * 基座媒体能力（ffmpeg / ffprobe）的回归用例。
 *
 * 覆盖三件事：
 *   1. **降级语义**：二进制缺失 / 文件不存在时探不到 0、截不到 false，且不抛异常
 *   2. **二进制定位**：自带二进制必须在 `plugin/cccms/bin/{windows,linux}/` 下，
 *      而不是还指回业务插件的目录；
 *   3. **体检**：`cccms:doctor` 的 `media` 分组零 error，且不残留对旧类
 *
 * 真正的探帧 / 截帧在有二进制时跑一次（自己造 1 秒测试视频，不依赖夹具文件）。
 */
return static function (): void {
    suite('媒体处理：ffmpeg / ffprobe 基座能力');

    test('二进制缺失时优雅降级，不抛异常', function (): void {
        MediaProcessor::setBinaries('/nonexistent/ffmpeg', '/nonexistent/ffprobe');

        ok(!MediaProcessor::available(), '不存在的二进制应判定为不可用');
        same(['duration' => 0, 'width' => 0, 'height' => 0], MediaProcessor::probe('/no/such/file.mp4'));
        ok(!MediaProcessor::captureCover('/no/such/file.mp4', sys_get_temp_dir() . '/cccms_should_not_exist.jpg'));

        MediaProcessor::setBinaries(null, null);
    });

    test('自带二进制按平台落在 plugin/cccms/bin 下', function (): void {
        $path = str_replace('\\', '/', FfmpegBinary::bundledPath('ffmpeg'));

        contains('/plugin/cccms/bin/', $path, '二进制应随 cccms 基座分发');
        contains(PHP_OS_FAMILY === 'Windows' ? '/windows/ffmpeg.exe' : '/linux/ffmpeg', $path);
        // 回收：能力下沉后不该再留在业务插件里（留一份就是 477MB 的重复）
    });

    test('doctor 的 media 分组零 error 且无旧类残留', function (): void {
        $errors = array_values(array_filter(
            MediaChecker::check(),
            static fn (array $finding): bool => $finding['level'] === 'error'
        ));

        same([], array_map(static fn (array $f): string => $f['msg'], $errors));
    });

    test('真实视频：能探到时长宽高并截出首帧封面', function (): void {
        if (!MediaProcessor::available()) {
            skipTest('当前环境无可用 ffmpeg（PATH 与自带二进制都不可执行）');
        }

        $video = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms_media_' . bin2hex(random_bytes(4)) . '.mp4';
        $cover = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms_media_' . bin2hex(random_bytes(4)) . '.jpg';

        try {
            // mpeg4 而不是 h264：内置编码器一定有，不依赖编译选项
            $gen = MediaRunner::run([
                FfmpegBinary::ffmpeg(), '-y',
                '-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x120:rate=10',
                '-c:v', 'mpeg4', '-pix_fmt', 'yuv420p',
                $video,
            ]);
            if ($gen['exit_code'] !== 0 || !is_file($video)) {
                skipTest('该 ffmpeg 构建缺少 lavfi / mpeg4，无法生成测试视频');
            }

            $meta = MediaProcessor::probe($video);
            same(160, $meta['width'], '宽度应探测到 160');
            same(120, $meta['height'], '高度应探测到 120');
            ok($meta['duration'] >= 1, '时长应至少 1 秒，实际：' . $meta['duration']);

            ok(MediaProcessor::captureCover($video, $cover), '封面应成功落盘');
            ok((int)filesize($cover) > 0, '封面文件不应为空');
        } finally {
            @unlink($video);
            @unlink($cover);
        }
    });
};
