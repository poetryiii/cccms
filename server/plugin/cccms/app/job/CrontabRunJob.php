<?php

declare(strict_types=1);

namespace plugin\cccms\app\job;

use plugin\cccms\support\CrontabRunner;
use plugin\cccms\support\JobHandler;
use RuntimeException;

/**
 * 长任务的异步执行（`sys_crontab.long_running = 1`）。
 *
 * ## 为什么要有这个作业
 *
 * 调度进程每秒 tick 一次，任务在 tick 内**同步**执行。一个跑 3 分钟的备份会把
 * 后续 tick 全部顺延 —— 调度本身不丢（`dueSlot` 会补跑），但「每秒一次」的任务
 * 在这 3 分钟里一次都不跑。把这个执行体从调度进程搬到队列进程，tick 立刻回到 1 秒。
 *
 * ## 与同步执行的关系
 *
 * **完全走同一个入口** `CrontabRunner::execute()`：运行锁、重叠保护、超时判定、
 * 租户身份（`asOwner`）全部复用，语义与同步执行一致，只是执行体换了进程。
 * 因此 `long_running` 不是一个"另一种跑法"，而只是"在哪跑"的开关。
 *
 * ## 时间轴谁推
 *
 * 调度侧：投递成功后就调 `CrontabRunner::scheduleNext()` 推进 `next_run_time`
 * （`Crontab::dispatch()`）。作业侧写日志用 `source = queue`，
 * `writeLogInner()` 只对 `source = cron` 推进时间轴，所以不会推两次。
 *
 * ## 投递失败怎么办
 *
 * 时间轴不推进 → `dueSlot()` 下一拍仍认为这一轮欠着 → 去重键（`CronMatcher`，TTL 120s）
 * 过期后会重新投递。也就是说「投递失败」最多晚 2 分钟，不会丢。
 */
final class CrontabRunJob implements JobHandler
{
    public function handle(array $payload): string
    {
        $id = (int)($payload['crontab_id'] ?? 0);
        if ($id <= 0) {
            // 参数错误：抛异常进重试 / 死信，让人看见
            throw new RuntimeException('缺少 crontab_id');
        }

        // 排队期间任务可能被停用 / 删除 / 进回收站：本轮作废。
        // 返回而不是抛异常 —— 这不是「执行失败」，重试也不会变好。
        $task = CrontabRunner::findEnabled($id);
        if ($task === null) {
            return "任务 #{$id} 已删除或停用，跳过本次异步执行";
        }

        $now    = time();
        $result = CrontabRunner::execute($task, $now, 'queue');
        CrontabRunner::writeLog($task, $result, $now, 'queue');

        // 与 cron 同步路径同一套重试语义：失败后投递一次延迟作业
        if ((int)$result['status'] === 0) {
            CrontabRunner::enqueueRetry($task, $now, 1);
        }

        $label = match ((int)$result['status']) {
            1       => '成功',
            2       => '跳过（上次未结束）',
            default => '失败',
        };

        return "异步执行：{$label}（{$result['cost']}ms）：{$result['output']}";
    }
}
