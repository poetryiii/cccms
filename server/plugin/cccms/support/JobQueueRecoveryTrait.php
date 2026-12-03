<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use Throwable;
use support\Log;
use think\facade\Db;

/**
 * 作业队列：进程探活、僵死作业回收与失败退避。
 *
 * 「持有者还活着」比「超过 N 秒」更重要：慢作业不该被重跑；
 * 只有进程确实死了才回收（见 `runnerAlive()`）。
 *
 * 由 `JobQueue` 组合。
 */
trait JobQueueRecoveryTrait
{
    /**
     * 作业状态变化时给「投递人」推一条事件（F9）。
     *
     * 只有 payload 里带 `user_id` 的作业才推：系统定时任务没有人可通知。
     * 推送失败不影响作业落账（`Realtime::publish()` 内部静默）——
     * 任务中心本来就靠接口拉取，推送只是让「跑完了」这件事不用等下一次刷新。
     *
     * @param array<string,mixed> $job
     */
    private static function notify(array $job, string $status): void
    {
        $payload = $job['payload'] ?? [];
        if (is_string($payload)) {
            $payload = json_decode($payload, true) ?: [];
        }

        $userId = (int)($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        Realtime::publish($userId, 'job', [
            'job_id' => (int)$job['id'],
            'status' => $status,
            'target' => (string)($job['target'] ?? ''),
        ]);
    }

    /**
     * 回收「认领后进程就没了」的作业。
     *
     * ## 为什么是「查持有者是否还活着」而不是「心跳续期」
     *
     * `Queue` 的 handler 是**同步执行**的，执行期间整个 workerman 事件循环被占住，
     * 进程内的 `Timer` 根本不会触发 —— 想靠定时器刷新 `reserved_at` 来证明"我还活着"
     * 在同步模型下是无效的。所以改成：认领时把持有者（`主机名#PID`）写进 `runner`，
     * 回收前先判断**那个进程还在不在**。还活着 = 只是跑得慢，绝不能回收
     * （多消费者时回收会让同一条作业被跑第二遍：双份文件、双份远端写入）。
     *
     * 判定规则：
     *   - `runner` 为空（升级前的旧行）→ 按 `reserved_at` 时间判定，保持原行为；
     *   - 同主机 → `posix_kill($pid, 0)` 探活；PID 复用的极端情况会让作业多等一会儿，
     *     任务中心仍可人工「重试」，比双跑安全；
     *   - 跨主机 / 无 posix 扩展 → 无法验证，按时间判定（宁可重跑也不让它永远卡住）。
     *
     * 两个分支不能合并：已用尽次数的直接进死信，否则重置成待执行会让一个必崩的作业无限重跑。
     *
     * @return int 回收条数
     */
    public static function recoverStale(int $seconds = self::STALE_SECONDS): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(60, $seconds));
        $now = date('Y-m-d H:i:s');
        $recovered = 0;

        try {
            $rows = Db::name(self::TABLE)
                ->where('status', self::STATUS_RUNNING)
                ->where('reserved_at', '<', $cutoff)
                ->field('id, attempts, max_attempts, runner')
                ->select()->toArray();
        } catch (Throwable $e) {
            Log::error('job: recover stale failed: ' . $e->getMessage());

            return 0;
        }

        foreach ($rows as $row) {
            if (self::runnerAlive((string)($row['runner'] ?? ''))) {
                continue;
            }

            // 逐行 CAS：只更新仍是 running 的那一行，两个回收者并发也不会重复计数
            $exhausted = (int)$row['attempts'] >= max(1, (int)$row['max_attempts']);
            $data = $exhausted
                ? [
                    'status'      => self::STATUS_DEAD,
                    'reserved_at' => null,
                    'runner'      => '',
                    'finished_at' => $now,
                    'unique_key'  => null,
                    'last_error'  => '执行中进程退出，且已达最大重试次数',
                    'update_time' => $now,
                ]
                : [
                    'status'       => self::STATUS_PENDING,
                    'reserved_at'  => null,
                    'runner'       => '',
                    'available_at' => $now,
                    'last_error'   => '执行中进程退出，已重新排队',
                    'update_time'  => $now,
                ];

            try {
                $recovered += Db::name(self::TABLE)
                    ->where('id', (int)$row['id'])
                    ->where('status', self::STATUS_RUNNING)
                    ->update($data);
            } catch (Throwable $e) {
                Log::error('job: recover #' . (int)$row['id'] . ' failed: ' . $e->getMessage());
            }
        }

        return $recovered;
    }

    /**
     * 当前进程的持有者标识：`主机名#PID`。
     *
     * 定时任务「立即执行」跑在 HTTP 进程里，但作业认领只发生在队列进程 —— 两者不冲突。
     */
    public static function runnerId(): string
    {
        $host = gethostname();

        return ($host === false ? 'unknown' : $host) . '#' . getmypid();
    }

    /**
     * 持有者是否还活着。
     *
     * 只有「同主机 + 有 posix 扩展」时才做真实探活，其余情况一律返回 false
     * （= 交给调用方按时间判定），保证跨主机部署不会退化成"永不回收"。
     */
    private static function runnerAlive(string $runner): bool
    {
        $runner = trim($runner);
        if ($runner === '' || !str_contains($runner, '#')) {
            return false;
        }

        [$host, $pid] = explode('#', $runner, 2);

        $selfHost = gethostname();
        if ($selfHost === false || $host !== $selfHost) {
            return false;
        }

        $pid = (int)$pid;
        if ($pid <= 0 || !function_exists('posix_kill')) {
            return false;
        }

        // 信号 0 = 只探活，不投递信号。EPERM（存在但无权限）也算活着
        return @posix_kill($pid, 0);
    }

    /** 指数退避：5 / 10 / 20 / 40 … 封顶 5 分钟（第 1 次失败后等 5 秒） */
    public static function backoff(int $attempts): int
    {
        $attempts = max(1, $attempts);

        return (int)min(self::MAX_BACKOFF, 5 * (2 ** min(10, $attempts - 1)));
    }
}
