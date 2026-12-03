<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;
use plugin\cccms\support\ExportTask;
use plugin\cccms\support\Import\Report;
use plugin\cccms\support\ImportTask;
use plugin\cccms\support\SysConfig;

/**
 * 消费异步导出任务（框架内置定时任务）。
 *
 * 高频（默认每 10 秒）跑一次，把待处理的导出任务逐个生成归档文件 ——
 * 导出接口只负责「落一条待处理记录」就返回，不阻塞在线请求。
 *
 * 顺带做归档文件清理：每次 tick 都调 `ExportTask::cleanup()`，
 * 保留期取 `export.keep_minutes`（默认 60 分钟），过期即删并置为「已过期」。
 *
 * 导入的中间文件也在这里清：导入没有自己的消费循环（执行走作业队列），
 * 但源文件与结果报告同样需要过期回收，借同一次 tick 处理，省一条定时任务。
 * 保留期取 `import.keep_minutes`（默认 1 天：报告要留得住人回来看）。
 */
class ExportTaskConsumer implements CrontabPlatformTask, CrontabTask
{
    /** 导入产物默认保留 1 天 */
    private const IMPORT_KEEP_MINUTES = 1440;

    public function run(array $params = []): string
    {
        $consumed = ExportTask::consume();
        $cleaned  = ExportTask::cleanup(SysConfig::getInt('export.keep_minutes', ExportTask::DEFAULT_KEEP_MINUTES));

        $keepMinutes  = SysConfig::getInt('import.keep_minutes', self::IMPORT_KEEP_MINUTES);
        $importFiles  = Report::cleanup($keepMinutes) + ImportTask::cleanupSources($keepMinutes);

        $parts = [];
        if ($consumed > 0) {
            $parts[] = "已生成 {$consumed} 个导出文件";
        }
        if ($cleaned > 0) {
            $parts[] = "清理 {$cleaned} 个过期导出";
        }
        if ($importFiles > 0) {
            $parts[] = "清理 {$importFiles} 个过期导入文件";
        }

        return $parts === [] ? '没有待处理的导出任务' : implode('；', $parts);
    }
}
