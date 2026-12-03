<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;
use support\Log;
use support\Redis;
use think\facade\Db;

/**
 * 作业队列：统计、最老待执行年龄、重试 / 移除 / 丢弃、心跳与日志。
 *
 * 这些是运维入口，只读或显式操作，不参与「领取作业」的并发路径，
 * 改这里不会把队列状态机改坏。
 *
 * 由 `JobQueue` 组合。
 */
trait JobQueueInspectTrait
{
    /**
     * 各状态计数 + 队列进程心跳年龄（秒；null = 从未心跳或 Redis 不可用）
     *
     * @return array<string, mixed>
     */
    public static function stats(): array
    {
        $out = [
            'pending' => 0,
            'running' => 0,
            'done'    => 0,
            'retry'   => 0,
            'dead'    => 0,
            'total'   => 0,
        ];

        try {
            $rows = Db::name(self::TABLE)
                ->field('status, COUNT(*) AS total')
                ->group('status')
                ->select()->toArray();
        } catch (Throwable) {
            $rows = [];
        }

        $map = [
            self::STATUS_PENDING => 'pending',
            self::STATUS_RUNNING => 'running',
            self::STATUS_DONE    => 'done',
            self::STATUS_RETRY   => 'retry',
            self::STATUS_DEAD    => 'dead',
        ];
        foreach ($rows as $row) {
            $key = $map[(int)$row['status']] ?? null;
            if ($key === null) {
                continue;
            }
            $out[$key] = (int)$row['total'];
            $out['total'] += (int)$row['total'];
        }

        $out['heartbeat_age'] = self::heartbeatAge();

        // 队头等了多久：队列被长作业堵住时，这个值会先失控（积压条数要等堆积才看得出来）
        $out['oldest_pending_age'] = self::oldestPendingAge();

        return $out;
    }

    /**
     * 最早到期且仍未开始的作业已经等了多久（秒）。
     *
     * 只算「早已到期」的：延迟投递 / 退避重试的行 `available_at` 在未来，
     * 它们的等待是设计内的，算进来会让指标永远不为 0。
     */
    private static function oldestPendingAge(): ?int
    {
        try {
            $at = Db::name(self::TABLE)
                ->where('status', self::STATUS_PENDING)
                ->where('available_at', '<=', date('Y-m-d H:i:s'))
                ->min('available_at');
        } catch (Throwable) {
            return null;
        }

        if ($at === null || $at === '') {
            return null;
        }

        $ts = strtotime((string)$at);

        return $ts === false ? null : max(0, time() - $ts);
    }

    /**
     * 人工重试：把作业打回待执行，并**重置 attempts**。
     *
     * 已完成的作业不允许重试（终态），否则一次误点会把「已完成」变成「待执行」，
     * 用户看到的状态会来回跳。
     */
    public static function retry(int $id): void
    {
        $job = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$job) {
            throw new ApiException(I18n::t('job.not_found'), ErrorCode::NOT_FOUND);
        }
        if ((int)$job['status'] === self::STATUS_DONE) {
            throw new ApiException(I18n::t('job.already_done'), ErrorCode::PARAM_INVALID);
        }

        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update([
            'status'       => self::STATUS_PENDING,
            'attempts'     => 0,
            'available_at' => $now,
            'reserved_at'  => null,
            'finished_at'  => null,
            'last_error'   => '',
            'update_time'  => $now,
        ]);
    }

    /**
     * 批量重放：把选中的作业一次打回待执行（attempts 重置口径与单条 `retry()` 一致）。
     *
     * 与单条重试的差别只有「出错怎么处理」：单条对已完成的会抛错，
     * 批量则**跳过并回报** —— 运维一次勾了 30 条死信，里面夹一条已成功的，
     * 不该整批失败、也不该让人手动剔掉那条再点一次。
     *
     * @param array<int,int> $ids
     * @return array{retried:int, skipped:int}
     */
    public static function batchRetry(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return ['retried' => 0, 'skipped' => 0];
        }

        $skipped = 0;
        if (count($ids) > self::BATCH_LIMIT) {
            $skipped = count($ids) - self::BATCH_LIMIT;
            $ids     = array_slice($ids, 0, self::BATCH_LIMIT);
        }

        // 先查状态再更新：需要区分「已成功」与「不存在」，两者都算跳过
        $replayable = array_map('intval', Db::name(self::TABLE)
            ->whereIn('id', $ids)
            ->where('status', '<>', self::STATUS_DONE)
            ->column('id'));

        $skipped += count($ids) - count($replayable);
        if ($replayable === []) {
            return ['retried' => 0, 'skipped' => $skipped];
        }

        $now      = date('Y-m-d H:i:s');
        $affected = (int)Db::name(self::TABLE)->whereIn('id', $replayable)->update([
            'status'       => self::STATUS_PENDING,
            'attempts'     => 0,
            'available_at' => $now,
            'reserved_at'  => null,
            'finished_at'  => null,
            'last_error'   => '',
            'update_time'  => $now,
        ]);

        return ['retried' => $affected, 'skipped' => $skipped];
    }

    /**
     * 删除作业（只允许已结束的：待执行 / 执行中的删掉等于丢任务）。
     *
     * @param array<int,int> $ids
     * @return int 实际删除条数
     */
    public static function remove(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return 0;
        }

        $deleted = Db::name(self::TABLE)
            ->whereIn('id', $ids)
            ->whereIn('status', [self::STATUS_DONE, self::STATUS_DEAD])
            ->delete();

        if ($deleted > 0) {
            Db::name(self::LOG_TABLE)->whereIn('job_id', $ids)->delete();
        }

        return (int)$deleted;
    }

    /**
     * 按幂等键前缀撤销**未结束**的作业（只删待执行 / 待重试，返回条数）。
     *
     * 用于「业务对象已经没了，排队中的作业也该一起作废」：例如定时任务被删除后，
     * 它的失败重试链不该再跑。已结束（成功 / 死信）的不动 —— 那是历史记录，
     * 删掉等于抹掉「曾经重试过几次」的证据。
     */
    public static function discard(string $uniquePrefix): int
    {
        $prefix = trim($uniquePrefix);
        if ($prefix === '') {
            return 0;
        }

        return (int)Db::name(self::TABLE)
            ->where('unique_key', 'like', $prefix . '%')
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_RETRY])
            ->delete();
    }

    /**
     * 单条作业的执行日志（最新在前）
     *
     * @return array{list: list<array<string, mixed>>, total: int}
     */
    public static function logs(int $jobId): array
    {
        return Db::name(self::LOG_TABLE)
            ->where('job_id', $jobId)
            ->order('id', 'desc')
            ->limit(50)
            ->select()->toArray();
    }

    public static function heartbeat(): void
    {
        try {
            Redis::set(self::HEARTBEAT_KEY, (string)time());
        } catch (Throwable) {
            // 心跳失败不影响消费
        }
    }

    public static function heartbeatAge(): ?int
    {
        try {
            $value = Redis::get(self::HEARTBEAT_KEY);
        } catch (Throwable) {
            return null;
        }

        return $value === null || $value === false || $value === '' ? null : max(0, time() - (int)$value);
    }

    private static function log(int $jobId, int $attempt, int $status, int $cost, string $output): void
    {
        try {
            Db::name(self::LOG_TABLE)->insert([
                'job_id'      => $jobId,
                'attempt'     => max(1, $attempt),
                'status'      => $status,
                'cost'        => max(0, $cost),
                'output'      => mb_substr($output, 0, self::OUTPUT_LIMIT),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            // 日志写失败不能反过来把作业判成失败（结果已经写进 sys_job 了）
            Log::error('job: write log failed: ' . $e->getMessage());
        }
    }
}
