<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;
use think\facade\Db;

/**
 * 指标采集：定时任务统计与 Prometheus 文本输出的小工具。
 *
 * 标签值要转义（换行 / 引号 / 反斜杠），否则一条异常任务名就能
 * 把整份 metrics 文本写坏。
 *
 * 由 `Metrics` 组合。
 */
trait MetricsCrontabTrait
{
    /** 定时任务状态最多导出多少个任务（按最近执行倒序） */
    private const CRONTAB_LIMIT = 100;

    /**
     * 最近一次执行状态（按任务去重）。
     *
     * 取最近 `CRONTAB_LIMIT` 条日志后按 `crontab_id` 去重保序，
     * 这样每个任务只出现一次、且是它的最新一条。
     *
     * @return array{status_lines:string[],time_lines:string[]}
     */
    private static function crontabStats(): array
    {
        try {
            $rows = Db::name('crontab_log')
                ->field(['crontab_id', 'name', 'status', 'run_time'])
                ->order('id', 'desc')
                ->limit(self::CRONTAB_LIMIT)
                ->select()
                ->toArray();
        } catch (Throwable) {
            return ['status_lines' => [], 'time_lines' => []];
        }

        $seen         = [];
        $statusLines  = [];
        $timeLines    = [];

        foreach ($rows as $row) {
            $id = (int)$row['crontab_id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $labels = sprintf(
                '{crontab_id="%d",name="%s"}',
                $id,
                self::escapeLabel((string)$row['name'])
            );

            $statusLines[] = 'cccms_crontab_last_run_status' . $labels . ' ' . (int)$row['status'];
            $timestamp     = $row['run_time'] ? (int)strtotime((string)$row['run_time']) ?: 0 : 0;
            $timeLines[]   = 'cccms_crontab_last_run_timestamp_seconds' . $labels . ' ' . $timestamp;
        }

        return ['status_lines' => $statusLines, 'time_lines' => $timeLines];
    }

    /**
     * 最近秩法取分位数（不插值）。
     *
     * 样本为空返回 0；`$q` 落在 `[0,1]`。
     *
     * @param int[] $sorted 已升序排列的样本
     */
    public static function quantile(array $sorted, float $q): float
    {
        $count = count($sorted);
        if ($count === 0) {
            return 0.0;
        }

        $index = (int)ceil($q * $count) - 1;
        $index = max(0, min($count - 1, $index));

        return (float)$sorted[$index];
    }

    /** Prometheus 标签值转义：反斜杠 / 双引号 / 换行必须转义，否则抓取端解析出错 */
    public static function escapeLabel(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }

    /** 数值渲染：整数字节不写小数点，浮点保留 6 位有效小数并去掉尾随 0 */
    public static function number(float $value): string
    {
        if (floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (string)(int)$value;
        }

        return rtrim(rtrim(sprintf('%.6f', $value), '0'), '.');
    }
}
