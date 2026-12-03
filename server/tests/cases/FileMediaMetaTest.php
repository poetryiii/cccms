<?php

declare(strict_types=1);

use plugin\cccms\app\logic\FileLogic;
use plugin\cccms\support\Media\FfmpegBinary;
use plugin\cccms\support\Media\MediaProcessor;
use plugin\cccms\support\Media\MediaRunner;
use plugin\cccms\support\storage\StorageDriver;
use Webman\Http\UploadFile;

/**
 * 附件媒体元数据（§5.6 P2）：视频探帧 / 首帧封面 / 封面对象生命周期。
 *
 * 这里守的是四条**容易被后续重构悄悄破坏**的前提：
 *   1. 探帧与截帧必须发生在 `FileStorage::upload()` **之前** —— 之后临时文件就没了，
 *      云驱动也没有「把对象读回来」的方法，只能永远没封面；
 *   2. 封面对象路径由 `path` 派生，一个附件只对应一个封面对象（重传不会越积越多）；
 *   3. `StorageGuard` 必须认 `cover_path` —— 否则封面直链一律 403，页面上全是破图；
 *   4. 彻底删除必须连带删封面 —— 否则库里没有任何记录指向它，成了永久孤儿。
 *
 * 真实视频那段用 ffmpeg 现场造 1 秒素材，不依赖夹具文件；没有可用二进制时跳过。
 */
return static function (): void {
    suite('附件媒体元数据与封面（§5.6 P2）');

    test('isVideo 认全部视频容器，且不误判图片 / 文档', function (): void {
        foreach (['mp4', 'MP4', '.mov', 'm4v', 'webm', 'flv', 'mkv', 'avi'] as $ext) {
            ok(MediaProcessor::isVideo($ext), $ext . ' 应判定为视频');
        }
        foreach (['jpg', 'png', 'pdf', 'zip', ''] as $ext) {
            ok(!MediaProcessor::isVideo($ext), $ext . ' 不应判定为视频');
        }
    });

    test('视频容器三处同口径（媒体层 / 存储层 / 上传白名单）', function (): void {
        // 存储层漏一个 = 能探帧却不校验内容（`.html` 改名 `.mkv` 一路落盘）
        foreach (MediaProcessor::VIDEO_EXT as $ext) {
            ok(StorageDriver::isVideoContainer($ext), '存储层缺容器规则：' . $ext);
        }
        foreach (['jpg', 'pdf', 'txt', 'zip'] as $ext) {
            ok(!StorageDriver::isVideoContainer($ext), '非视频不该走容器校验：' . $ext);
        }

        // 白名单漏一个 = "支持"只停在纸面，附件库仍 422
        $root = dirname(__DIR__, 2) . '/plugin/cccms';
        $cfg  = (array)require $root . '/config/filesystem.php';
        foreach (MediaProcessor::VIDEO_EXT as $ext) {
            ok(in_array($ext, (array)($cfg['allow_ext'] ?? []), true), 'filesystem.allow_ext 缺 ' . $ext);
        }

        $seed = (string)file_get_contents($root . '/db/seed.sql');
        preg_match("/'upload\.ext_allow'.*?'([a-z0-9]+(?:,[a-z0-9]+){5,})'/s", $seed, $m);
        ok(isset($m[1]), 'seed.sql 应有 upload.ext_allow 的默认值');
        $seedExt = array_map('trim', explode(',', $m[1] ?? ''));
        foreach (MediaProcessor::VIDEO_EXT as $ext) {
            ok(in_array($ext, $seedExt, true), 'seed.sql 的 ext_allow 缺 ' . $ext);
        }
    });

    test('容器头判定：各容器魔数位置正确，HTML 改名一律不匹配', function (): void {
        $isoBmff = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00";
        foreach (['mp4', 'mov', 'm4v'] as $ext) {
            ok(StorageDriver::containerMatches($isoBmff, $ext), $ext . ' 应识别为 ISO BMFF（offset 4 的 ftyp）');
            // 前 4 字节是 box 长度，不是 ftyp —— 只看开头会误判
            ok(!StorageDriver::containerMatches('ftypisom' . str_repeat("\x00", 8), $ext), $ext . ' 不能只看开头');
        }

        foreach (['webm', 'mkv'] as $ext) {
            ok(StorageDriver::containerMatches("\x1A\x45\xDF\xA3\x01\x00\x00\x00", $ext), $ext . ' 应识别为 EBML');
            ok(!StorageDriver::containerMatches($isoBmff, $ext), $ext . ' 不能把 mp4 头当 EBML');
        }

        ok(StorageDriver::containerMatches("FLV\x01\x05\x00\x00\x00\x09", 'flv'), 'flv 以 FLV 开头');
        ok(StorageDriver::containerMatches("RIFF\x24\x00\x00\x00AVI LIST", 'avi'), 'avi 是 RIFF + AVI ');
        // RIFF 是通用容器（wav 也是 RIFF），必须再看 offset 8 的 AVI 标记
        ok(!StorageDriver::containerMatches("RIFF\x24\x00\x00\x00WAVEfmt ", 'avi'), 'wav 不能当 avi 放行');

        $html = "<html><script>alert(1)</script></html>\n";
        foreach (MediaProcessor::VIDEO_EXT as $ext) {
            ok(!StorageDriver::containerMatches($html, $ext), 'HTML 内容不能通过 .' . $ext . ' 的容器校验');
        }
    });

    test('封面对象路径由源文件路径派生，一个附件只有一个封面', function (): void {
        $method = new ReflectionMethod(FileLogic::class, 'coverPathOf');
        $method->setAccessible(true);

        same('20261113/abc.cover.jpg', $method->invoke(null, '20261113/abc.mp4'));
        // 只剥最后一段扩展名：文件名里的点要保留，否则两个附件可能撞到同一 key
        same('20261113/v1.2.cover.jpg', $method->invoke(null, '20261113/v1.2.webm'));
        // 无扩展名时不丢原路径
        same('abc.cover.jpg', $method->invoke(null, 'abc'));
    });

    test('探帧发生在上传之前（临时文件还在时才拿得到）', function (): void {
        $logic = (string)file_get_contents(dirname(__DIR__, 2) . '/plugin/cccms/app/logic/FileLogic.php');

        $analyze = strpos($logic, '$media = self::analyzeMedia($file);');
        $upload  = strpos($logic, '$info = FileStorage::upload($file, $maxBytes);');

        ok($analyze !== false, 'FileLogic::upload() 应调用 analyzeMedia()');
        ok($upload !== false, 'FileLogic::upload() 应调用 FileStorage::upload()');
        ok($analyze < $upload, 'analyzeMedia() 必须在 FileStorage::upload() 之前 —— 之后再调用只能拿到已移走的临时文件');
    });

    test('StorageGuard 按 cover_path / thumb_path 也能反查父附件（否则派生对象全 403）', function (): void {
        $guard = (string)file_get_contents(dirname(__DIR__, 2) . '/plugin/cccms/app/middleware/StorageGuard.php');

        contains("->whereOr('cover_path', \$object)", $guard, '封面直链要能查回父附件');
        contains("->whereOr('thumb_path', \$object)", $guard, '缩略图直链要能查回父附件');
    });

    test('彻底删除连带删封面与缩略图对象', function (): void {
        $recycle = (string)file_get_contents(dirname(__DIR__, 2) . '/plugin/cccms/app/logic/RecycleLogic.php');

        contains("'path', 'cover_path', 'thumb_path'", $recycle, '附件彻底删除要同时取 path / cover_path / thumb_path');
    });

    test('schema 声明派生列 + 索引，且基线已抬到最新迁移', function (): void {
        $root = dirname(__DIR__, 2) . '/plugin/cccms';
        $sql  = (string)file_get_contents($root . '/db/schema.sql');

        preg_match('/CREATE TABLE IF NOT EXISTS `sys_file` \((.*?)\) ENGINE=/s', $sql, $block);
        ok(isset($block[1]), 'schema.sql 应有 sys_file 建表语句');

        foreach (['duration', 'width', 'height', 'cover_path', 'thumb_path'] as $column) {
            contains('`' . $column . '`', $block[1], 'sys_file 缺列 ' . $column);
        }
        contains('KEY `idx_cover_path` (`cover_path`)', $block[1], 'StorageGuard 反查封面需要索引');
        contains('KEY `idx_thumb_path` (`thumb_path`)', $block[1], 'StorageGuard 反查缩略图需要索引');
        // 基线写「不低于」而不是「等于」：后续任何一次抬升
        // 都会改掉这一行的字面值，断言等值等于每加一列都得改一次测试
        $baseline = (string)\plugin\cccms\support\Migrator::schemaBaseline();
        ok(
            $baseline !== '' && strcmp($baseline, '20261113170000') >= 0,
            '结构已写进 schema.sql，基线必须不低于 sys_file 缩略图迁移（否则全新库重放 ALTER 报 1060），实际：' . $baseline
        );
    });

    test('缩略图对象路径带输出格式后缀（不与封面撞 key）', function (): void {
        $method = new ReflectionMethod(FileLogic::class, 'thumbPathOf');
        $method->setAccessible(true);

        same('20261113/abc.thumb.jpg', $method->invoke(null, '20261113/abc.jpg', 'jpg'));
        // png 源转 png：后缀跟输出格式走，不是源文件后缀
        same('20261113/abc.thumb.png', $method->invoke(null, '20261113/abc.gif', 'png'));
        // 与封面是不同 key，互不覆盖
        ok($method->invoke(null, '20261113/abc.jpg', 'jpg') !== '20261113/abc.cover.jpg');
        // 空格式兜底 jpg，不能拼出 `.thumb.` 这种非法后缀
        same('20261113/abc.thumb.jpg', $method->invoke(null, '20261113/abc', ''));
    });

    test('真实视频：analyzeMedia 探出时长宽高并拿到封面字节', function (): void {
        if (!MediaProcessor::available()) {
            skipTest('当前环境无可用 ffmpeg');
        }

        $video = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms_meta_' . bin2hex(random_bytes(4)) . '.mp4';
        try {
            $gen = MediaRunner::run([
                FfmpegBinary::ffmpeg(), '-y',
                '-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x120:rate=10',
                '-c:v', 'mpeg4', '-pix_fmt', 'yuv420p',
                $video,
            ]);
            if ($gen['exit_code'] !== 0 || !is_file($video)) {
                skipTest('该 ffmpeg 构建缺少 lavfi / mpeg4');
            }

            $method = new ReflectionMethod(FileLogic::class, 'analyzeMedia');
            $method->setAccessible(true);

            /** @var array{duration:int,width:int,height:int,cover_body:?string} $meta */
            $meta = $method->invoke(null, new UploadFile($video, 'test.mp4', 'video/mp4', UPLOAD_ERR_OK));

            same(160, $meta['width']);
            same(120, $meta['height']);
            ok($meta['duration'] >= 1, '时长应至少 1 秒');
            ok(is_string($meta['cover_body']) && $meta['cover_body'] !== '', '应拿到封面 jpg 字节');
        } finally {
            @unlink($video);
        }
    });

    test('真实图片：大图生成缩略图、小图不生成（只缩不放）', function (): void {
        if (!MediaProcessor::available()) {
            skipTest('当前环境无可用 ffmpeg');
        }

        $method = new ReflectionMethod(FileLogic::class, 'analyzeMedia');
        $method->setAccessible(true);

        $render = static function (int $width, int $height): string {
            $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cccms_img_' . bin2hex(random_bytes(4)) . '.png';
            $gen  = MediaRunner::run([
                FfmpegBinary::ffmpeg(), '-y',
                '-f', 'lavfi', '-i', 'testsrc=size=' . $width . 'x' . $height . ':duration=1:rate=1',
                '-frames:v', '1',
                $file,
            ]);
            if ($gen['exit_code'] !== 0 || !is_file($file)) {
                skipTest('该 ffmpeg 构建缺少 lavfi / png 编码器');
            }

            return $file;
        };

        $big = $render(400, 300);
        $small = $render(200, 150);
        try {
            /** @var array{width:int,height:int,thumb_body:?string,thumb_ext:string,cover_body:?string} $bigMeta */
            $bigMeta = $method->invoke(null, new UploadFile($big, 'big.png', 'image/png', UPLOAD_ERR_OK));
            same(400, $bigMeta['width'], '图片也要探宽高');
            same(300, $bigMeta['height']);
            ok(is_string($bigMeta['thumb_body']) && $bigMeta['thumb_body'] !== '', '大图应生成缩略图');
            same('png', $bigMeta['thumb_ext'], 'png 源输出 png，保住透明通道');
            same(null, $bigMeta['cover_body'], '图片不该有视频封面');

            /** @var array{thumb_body:?string} $smallMeta */
            $smallMeta = $method->invoke(null, new UploadFile($small, 'small.png', 'image/png', UPLOAD_ERR_OK));
            same(null, $smallMeta['thumb_body'], '源图不超过阈值时不生成缩略图（避免糊图 + 白跑一次解码）');
        } finally {
            @unlink($big);
            @unlink($small);
        }
    });
};
