<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;
use think\facade\Db;

/**
 * 清理作业队列与定时任务的终态历史行（框架内置定时任务，默认每天 04:30）。
 *
 * ## 为什么需要
 *
 * `sys_job` / `sys_job_log` / `sys_crontab_log` 只增不减：
 *   - `sys_job` 上有唯一索引 `uk_job_unique`（幂等键），表越大插入越慢，
 *     而队列是**所有异步任务**的入口，这个成本被每次投递乘一遍；
 *   - `sys_crontab_log` 每次执行一行，攒两年之后备份 / 还原越来越慢，
 *     而它只在「翻最近几次为什么失败」时有用。
 *
 * `LogCleanTask` 只管 `sys_log`，明确写了不给 crontab 日志定保留策略，所以这里单独成任务。
 *
 * ## 只删终态
 *
 * `sys_job.status`：0 待执行 / 1 执行中 / 2 成功 / 3 失败待重试 / 4 死信。
 * 只删 **2 与 4**：删掉待执行或待重试的行等于丢任务，删掉执行中的行会让
 * `recoverStale()` 找不到持有者、也无法续期。
 *
 * ## 参数（`sys_crontab.params`）
 *
 * ```json
 * {"days": 30, "batch": 2000, "max": 50000}
 * ```
 *
 * `days` 保留天数；`batch` 单批删除行数（小批多次，避免一条大 DELETE 长时间持锁）；
 * `max` 单表单轮删除上限，没删完的下一轮继续 —— 首次上线遇到百万级历史行时不会把库锁住。
 */
class JobRetentionCleanTask implements CrontabPlatformTask, CrontabTask
{
    /** 保留天数默认值：与 `log.keep_days` 默认值一致，便于运维只记一个数 */
    private const DEFAULT_DAYS = 30;

    /** 单批删除行数 */
    private const DEFAULT_BATCH = 2000;

    /** 单表单轮删除上限（超出部分留给下一次执行，每天跑一次足够收敛） */
    private const DEFAULT_MAX = 50000;

    public function run(array $params = []): string
    {
        $days = (int)($params['days'] ?? self::DEFAULT_DAYS);
        if ($days <= 0) {
            return '已跳过：保留天数必须大于 0';
        }

        $batch = max(100, (int)($params['batch'] ?? self::DEFAULT_BATCH));
        $max   = max($batch, (int)($params['max'] ?? self::DEFAULT_MAX));

        $before = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $jobs = self::purge('job', 'update_time', $before, $batch, $max, static function ($query): void {
            // 只删成功 / 死信：其余状态要么还没跑，要么还会被重试
            $query->whereIn('status', [2, 4]);
        });
        $jobLogs     = self::purge('job_log', 'create_time', $before, $batch, $max);
        $crontabLogs = self::purge('crontab_log', 'run_time', $before, $batch, $max);

        return sprintf(
            '已清理 %s 之前的终态作业 %d 条、作业日志 %d 条、定时任务日志 %d 条',
            $before,
            $jobs,
            $jobLogs,
            $crontabLogs
        );
    }

    /**
     * 分批删除，返回实际删除条数。
     *
     * @param string        $table      表名（不含前缀）
     * @param string        $timeColumn 判定时间列
     * @param string        $before     只删早于该时间的行
     * @param int           $batch      单批行数
     * @param int           $max        单轮上限
     * @param callable|null $filter     追加条件（如「只删终态」）；入参是查询构造器
     */
    private static function purge(
        string $table,
        string $timeColumn,
        string $before,
        int $batch,
        int $max,
        ?callable $filter = null
    ): int {
        $total = 0;

        while ($total < $max) {
            $limit = min($batch, $max - $total);
            $query = Db::name($table)->where($timeColumn, '<', $before);

            if ($filter !== null) {
                $filter($query);
            }

            $deleted = (int)$query->limit($limit)->delete();
            $total  += $deleted;

            // 没删满一批说明已经清完（或剩余行不满足条件），不必再查
            if ($deleted < $limit) {
                break;
            }
        }

        return $total;
    }
}
