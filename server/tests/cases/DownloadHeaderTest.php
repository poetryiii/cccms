<?php

declare(strict_types=1);

use plugin\cccms\support\Csv;
use plugin\cccms\support\Download;

/**
 * 下载响应头（`Content-Disposition`）的统一口径。
 *
 * 这条链路的价值全在「边界」上：
 *   - 中文名必须靠 RFC 5987 的 `filename*`，否则浏览器乱码；
 *   - 老浏览器只认 `filename`，所以必须给一个纯 ASCII 兜底；
 *   - 文件名来自用户上传（附件原名），其中可能带引号 / 换行 —— 直接拼进响应头
 *     就是**响应头注入**（`\r\n` 后面可以塞任意头）。
 *
 * 之前 Csv / ExportTask / BackupLogic 各写一份，口径已经出现细微差异
 * （Csv 保留字母数字，另两处保留点号）；收敛到 Download 后这里钉住行为。
 */
return static function (): void {
    suite('下载响应头：中文名 / 注入防护 / 各导出入口口径一致');

    test('中文名同时给出 ASCII 兜底名与 RFC 5987 的 UTF-8 名', function (): void {
        $header = Download::disposition('操作日志.csv');

        same(
            'attachment; filename="____.csv"; filename*=UTF-8\'\'' . rawurlencode('操作日志.csv'),
            $header,
            '中文按字符替换成下划线（不是按字节），filename* 用 rawurlencode'
        );
    });

    test('引号 / 换行 / NUL 不会注入响应头', function (): void {
        $header = Download::disposition("a\"b\r\nX-Injected: 1\0.jpg");

        ok(!str_contains($header, "\r"), '不能出现 CR');
        ok(!str_contains($header, "\n"), '不能出现 LF');
        ok(!str_contains($header, "\0"), '不能出现 NUL');
        ok(!str_contains($header, 'X-Injected: 1"'), '注入串必须被下划线破坏');
        ok(str_contains($header, 'filename*=UTF-8\'\''), 'filename* 仍须保留');
    });

    test('空名回落到 download', function (): void {
        contains('filename="download"', Download::disposition('   '));
    });

    test('Csv / 导出任务 / 备份 三个入口的编码口径一致', function (): void {
        $csv = Csv::download('操作日志', ['a'], [['1']])->getHeader('Content-Disposition');
        same(Download::disposition('操作日志.csv'), $csv, 'Csv 必须直接复用 Download');

        $source = (string)file_get_contents(
            dirname(__DIR__, 2) . '/plugin/cccms/support/ExportTask.php'
        );
        ok(
            str_contains($source, 'Download::disposition('),
            'ExportTask 不该再自己拼 Content-Disposition'
        );
        ok(
            !str_contains($source, 'private static function disposition('),
            'ExportTask 的私有实现应已删除'
        );

        $backup = (string)file_get_contents(
            dirname(__DIR__, 2) . '/plugin/cccms/app/logic/BackupLogic.php'
        );
        ok(str_contains($backup, 'Download::disposition('), 'BackupLogic 应复用 Download');
        ok(
            !str_contains($backup, 'private static function disposition('),
            'BackupLogic 的私有实现应已删除'
        );
    });
};
