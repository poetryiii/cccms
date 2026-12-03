<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;
use plugin\cccms\support\LogAnchor;

/**
 * 每日生成审计链外部锚点（平台级）。
 *
 * 跨租户的链只有一条，因此任务必须平台级、每天一次。`LogAnchor::daily()` 幂等，
 * 补跑 / 重复触发不会产生第二份。生成后由运维把 `runtime/anchors/` 同步到库外。
 */
class AuditAnchorTask implements CrontabPlatformTask, CrontabTask
{
    public function run(array $params = []): string
    {
        $anchor = LogAnchor::daily();

        return sprintf(
            '锚点 %s 已生成（链尾 id=%d），目录：%s',
            (string)$anchor['date'],
            (int)$anchor['tail_id'],
            LogAnchor::dir()
        );
    }
}
