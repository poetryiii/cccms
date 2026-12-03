<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\app\logic\ApprovalLogic;
use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;
use plugin\cccms\support\I18n;
use think\facade\Db;

/**
 * 审批单「审批中」僵死状态对账（平台级定时任务，默认每 5 分钟）。
 *
 * `approve()` 先把单据置为 1 审批中，再执行动作、最后落终态。若进程在这中间被 kill
 * （部署重启 / OOM），没有任何人会把状态改回来 —— 单据永远停在「审批中」，
 * 既不能重试也不能撤回，前端角标也一直挂着。
 *
 * 这里是**平台级**任务：它要跨越所有租户扫描，因此标记 `CrontabPlatformTask`，
 * 租户管理员看不到也建不了。写回时按 id 精确定位，不依赖请求上下文里的租户。
 */
class ApprovalReconcileTask implements CrontabPlatformTask, CrontabTask
{
    /** 超过该分钟数仍停在「审批中」，判定为执行进程已中断 */
    public const DEFAULT_STALE_MINUTES = 30;

    public function run(array $params = []): string
    {
        $minutes = max(1, (int)($params['minutes'] ?? self::DEFAULT_STALE_MINUTES));
        $cutoff  = date('Y-m-d H:i:s', time() - $minutes * 60);

        $ids = Db::name('approval')
            ->where('status', ApprovalLogic::STATUS_APPROVING)
            ->where('update_time', '<', $cutoff)
            ->limit(500)
            ->column('id');

        if ($ids === []) {
            return '没有僵死的审批单';
        }

        $reason = I18n::t('approval.exec_internal_error', ['trace' => 'reconcile']);
        $now    = date('Y-m-d H:i:s');

        // 一条 UPDATE 收口：比逐行 update 少 N 次往返，也不会在半途留下不一致
        $affected = (int)Db::name('approval')
            ->whereIn('id', $ids)
            ->where('status', ApprovalLogic::STATUS_APPROVING)
            ->update([
                'status'       => ApprovalLogic::STATUS_FAILED,
                'exec_message' => $reason,
                'update_time'  => $now,
            ]);

        return sprintf('已将 %d 条僵死审批单置为失败（超过 %d 分钟）', $affected, $minutes);
    }
}
