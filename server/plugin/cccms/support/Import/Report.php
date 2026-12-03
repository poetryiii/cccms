<?php

declare(strict_types=1);

namespace plugin\cccms\support\Import;

use plugin\cccms\support\ApiException;
use plugin\cccms\support\Csv;
use plugin\cccms\support\Download;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\I18n;
use Webman\Http\Response;

/**
 * 导入结果归档：行级报告 CSV + 汇总 JSON，落在 `runtime/imports/{作业ID}.{csv,json}`。
 *
 * ## 为什么报告要落盘而不是直接回给前端
 *
 * 导入是异步的：用户提交完就关页面了，回来时前端手上只有作业 ID。错误清单少则几十、
 * 多则几千行，塞进作业日志（`sys_job_log.output` 上限 2000 字符）会被截断，塞进接口
 * 响应又没法长期保存。落成文件后，「下载结果」与「重新上传改好的表」是同一个动作。
 *
 * ## 为什么不放 public/storage
 *
 * 报告里是业务数据（哪怕只是错行）。走 `runtime/` 且下载接口做归属校验，
 * 与导出归档同一口径：文件不对外可达，只能通过带鉴权的接口取。
 */
final class Report
{
    private const DIR = 'imports';

    /**
     * 写一份导入结果归档。
     *
     * @param string $key 归档键：用**上传令牌**而不是作业 ID —— 作业处理器只拿得到 payload，
     *                    拿不到自己的作业 ID；用令牌还能让「同一个文件重跑」覆盖同一份报告，
     *                    不会在 `runtime/imports` 堆出同一张表的多个版本。
     * @param array{total:int,success:int,skip:int,failed:int} $summary
     * @param array<int,array{row:int,column:string,value:string,message:string}> $errors
     * @return string 相对 `runtime/` 的路径
     */
    public static function write(string $key, array $summary, array $errors): string
    {
        $key = self::assertKey($key);
        $dir = self::dir();
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ApiException(I18n::t('import.report_write_failed'), ErrorCode::SERVICE_UNAVAILABLE);
        }

        $rows = [];
        foreach ($errors as $error) {
            $rows[] = [$error['row'], $error['column'], $error['value'], $error['message']];
        }

        $csv = Csv::encode(
            [I18n::t('import.report_row'), I18n::t('import.report_column'), I18n::t('import.report_value'), I18n::t('import.report_reason')],
            $rows
        );

        if (file_put_contents($dir . '/' . $key . '.csv', $csv) === false) {
            throw new ApiException(I18n::t('import.report_write_failed'), ErrorCode::SERVICE_UNAVAILABLE);
        }

        // 汇总单独一份 JSON：状态接口据此回显「成功几行、失败几行」，不必解析报告
        $summary['errors'] = count($errors);
        $summary['finished_at'] = date('Y-m-d H:i:s');
        file_put_contents($dir . '/' . $key . '.json', (string)json_encode($summary, JSON_UNESCAPED_UNICODE));

        return self::DIR . '/' . $key . '.csv';
    }

    /** @return array<string,mixed>|null */
    public static function summary(string $key): ?array
    {
        $file = self::dir() . '/' . self::assertKey($key) . '.json';
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string)file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /** 报告是否已生成（作业还在跑时为 false，前端据此决定要不要显示下载按钮） */
    public static function exists(string $key): bool
    {
        return is_file(self::dir() . '/' . self::assertKey($key) . '.csv');
    }

    /**
     * 下载报告。
     *
     * 没有失败行也照样生成一份只有表头的报告：用户点了「下载结果」就该拿到文件，
     * 而不是一个「没有错误」的空状态 —— 后者没法归档、也没法转给别人看。
     */
    public static function download(string $key, string $title): Response
    {
        $key  = self::assertKey($key);
        $file = self::dir() . '/' . $key . '.csv';
        if (!is_file($file)) {
            throw new ApiException(I18n::t('import.report_not_ready'), ErrorCode::NOT_FOUND);
        }

        return new Response(200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => Download::disposition($title . '.csv'),
            'Cache-Control'       => 'no-store',
        ], (string)file_get_contents($file));
    }

    /**
     * 清理过期报告（由定时任务调用，避免 `runtime/imports` 无限增长）。
     *
     * @return int 删除的文件数
     */
    public static function cleanup(int $minutes): int
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            return 0;
        }

        $before = time() - max(1, $minutes) * 60;
        $count  = 0;
        foreach (glob($dir . '/*.{csv,json}', GLOB_BRACE) ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $before && @unlink($file)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 归档键白名单：只允许字母数字与 `_ -`，长度 8~64。
     *
     * 这个键会拼进文件路径，不校验就等于把 `../` 交给前端。
     */
    private static function assertKey(string $key): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) !== 1) {
            throw new ApiException(I18n::t('import.report_not_ready'), ErrorCode::PARAM_INVALID);
        }

        return $key;
    }

    private static function dir(): string
    {
        return runtime_path() . '/' . self::DIR;
    }
}
