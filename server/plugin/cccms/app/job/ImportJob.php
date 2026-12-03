<?php

declare(strict_types=1);

namespace plugin\cccms\app\job;

use plugin\cccms\support\ImportTask;
use plugin\cccms\support\JobHandler;

/**
 * 执行一条导入：解析 → 校验 → 逐行写库 → 产出结果报告。
 *
 * 与 `ExportJob` 同一套取舍：作业只负责「什么时候跑」，任务状态、重试、死信、
 * 人工重放都交给作业框架 —— 导入跑到一半进程被杀，重放一次即可，不需要另造状态机。
 */
final class ImportJob implements JobHandler
{
    public function handle(array $payload): string
    {
        // 参数缺失要抛异常而不是 return：那是投递侧的 bug，应该进重试/死信被人看见
        return ImportTask::run($payload);
    }
}
