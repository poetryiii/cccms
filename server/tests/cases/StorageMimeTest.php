<?php

declare(strict_types=1);

use plugin\cccms\support\ApiException;
use plugin\cccms\support\storage\StorageDriver;
use Webman\Http\UploadFile;

return static function (): void {
    suite('上传 MIME（R-07 存服务端探测值）');

    test('入库 MIME 取服务端探测值，客户端上报值被忽略', function (): void {
        if (!class_exists(\finfo::class)) {
            Suite::$skipped++;
            echo '  ' . Suite::color('○ 跳过', 'gray') . " MIME 探测（缺少 finfo 扩展）\n";
            return;
        }

        // 1x1 PNG（真实内容），但客户端谎报为 text/html
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );
        $tmp = tempnam(sys_get_temp_dir(), 'cccms-mime-');
        file_put_contents($tmp, $png);

        $file = new UploadFile($tmp, 'evil.html', 'text/html', UPLOAD_ERR_OK);

        $mime = StorageDriver::probeMime($file);
        unlink($tmp);

        same('image/png', $mime, '应以 finfo 探测到的 image/png 入库，而不是客户端上报的 text/html');
    });

    test('finfo 不可用 / 探测为 octet-stream 时回退客户端上报值（不让整列为空）', function (): void {
        $tmp = tempnam(sys_get_temp_dir(), 'cccms-mime-');
        file_put_contents($tmp, 'plain text without magic bytes');

        $file = new UploadFile($tmp, 'a.unknownext', 'application/x-custom', UPLOAD_ERR_OK);
        $mime = StorageDriver::probeMime($file);
        unlink($tmp);

        ok($mime !== '', 'MIME 不应为空');
        // finfo 可用时把无魔数文本识别为 text/plain，不可用时回退客户端值，两者都不该是 octet-stream
        ok(
            $mime === 'text/plain' || $mime === 'application/x-custom',
            "无可识别魔数时应给出可用值，实际 {$mime}"
        );
    });

    /*
     * 后缀与内容不符时按内容纠偏（`.png` 外壳的 JPEG → `.jpg`），而不是直接 422。
     * 场景来自真实反馈：网页另存 / 聊天工具保存的图片，后缀被统一改成 .png，内容是 JPEG。
     */
    test('后缀与内容不符时按内容纠正扩展名', function (): void {
        same('jpg', StorageDriver::resolveExt('png', 'image/jpeg'), 'png 外壳的 JPEG 应纠正为 jpg');
        same('jpg', StorageDriver::resolveExt('webp', 'image/jpeg'), 'webp 外壳的 JPEG 应纠正为 jpg');
        same('png', StorageDriver::resolveExt('jpg', 'image/png'), 'jpg 外壳的 PNG 应纠正为 png');
        same('docx', StorageDriver::resolveExt('zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'zip 外壳的 docx 应纠正为 docx');
    });

    test('后缀与内容一致 / 类型未收录时不改动扩展名', function (): void {
        same(null, StorageDriver::resolveExt('jpg', 'image/jpeg'), '一致时不改动');
        same(null, StorageDriver::resolveExt('txt', 'image/jpeg'), '未收录魔数规则的类型不做内容校验');
        same(null, StorageDriver::resolveExt('png', null), '探测失败时不改动');
    });

    test('纠偏后展示名与下载名同步改成正确后缀', function (): void {
        same('福利活动.jpg', StorageDriver::alignOriginalName('福利活动.png', 'jpg'), '原名后缀应被替换');
        same('a.jpg.jpg', StorageDriver::alignOriginalName('a.jpg.webp', 'jpg'), '只替换最后一段后缀');
        same('无后缀.jpg', StorageDriver::alignOriginalName('无后缀', 'jpg'), '无后缀时补上');
        same('a.JPG', StorageDriver::alignOriginalName('a.JPG', 'jpg'), '已经一致时保持用户原样');
    });

    test('内容危险且无法纠偏时仍然拒绝（纠偏不是放行）', function (): void {
        foreach (['text/html', 'image/svg+xml', 'text/x-php'] as $mime) {
            $rejected = false;
            try {
                StorageDriver::resolveExt('png', $mime);
            } catch (ApiException $e) {
                $rejected = str_contains($e->getMessage(), '不符');
            }
            same(true, $rejected, "png 外壳的 {$mime} 必须拒绝");
        }
    });
};
