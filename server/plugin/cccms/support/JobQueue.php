<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use support\Log;
use support\Redis;
use think\facade\Db;
use Throwable;

/**
 * 异步作业队列（F5）。
 *
 * ## 为什么以数据库为事实源
 *
 * 队列里最不能丢的是「任务本身」。把作业存在 Redis 里，一旦 flush / 换实例 / 内存淘汰，
 * 任务就凭空消失且无从对账；而 `sys_job` 是普通表，能查、能改、能补跑、能进备份。
 * Redis 在这里只承担**心跳**这类可丢的信息。
 *
 * 同理，**幂等去重走唯一索引而不是 Redis SETNX**：`unique_key` 加唯一索引，
 * 且只对「未结束」的作业生效（结束时置 NULL，MySQL 唯一索引允许多个 NULL，
 * 等价于部分唯一索引）。Redis 挂了不会让幂等失效。
 *
 * ## 状态机
 *
 * ```
 *   0 待执行 ──认领──> 1 执行中 ──成功──> 2 成功（终态）
 *      ↑                  │
 *      │                  └──失败且还有次数──> 3 失败待重试 ──到期──> 0/1
 *      └──────────────────────── 失败且次数用尽 ──> 4 死信（终态，可人工重试）
 * ```
 *
 * `attempts` 在**认领时**就 +1，而不是等失败才加：进程被 kill 时根本没有机会写失败，
 * 靠认领计数才能避免「一个必崩的作业被无限重跑」。
 *
 * ## 调度顺序：严格 FIFO，不允许插队
 *
 * 认领只按 `id` 升序 —— **不再看 `priority`**。多 worker 共用取任务池时，
 * 优先级排序等于「后入队的高优先级作业可以插到所有排队作业前面」，复制 / 视频转存
 * 这类高频写操作会把定时同步饿在后面，表现是「复制很快、同步和提审莫名变慢」。
 *
 * 历史上还有一个 `priority` 列与同名调用参数，随 FIFO 改造一并移除：调用方即使
 * 继续传 `priority` 也会被忽略。队列隔离仍然靠进程的 `queues` / `exclude`
 * （export、reaudit 各有独立进程）。
 */
final class JobQueue
{
    use JobQueueRecoveryTrait;
    use JobQueueInspectTrait;

    public const TABLE = 'job';
    public const LOG_TABLE = 'job_log';

    public const STATUS_PENDING = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_RETRY   = 3;
    public const STATUS_DEAD    = 4;

    /** 执行中作业的认领过期时间：超过即认为进程已死，回收重跑 */
    public const STALE_SECONDS = 900;

    /** 退避上限（秒）：前几次 5/10/20… 最多 5 分钟 */
    private const MAX_BACKOFF = 300;

    /** 输出文本落库上限，防止一个作业把日志表写爆 */
    private const OUTPUT_LIMIT = 2000;

    /**
     * 批量重放上限：一次点下去让几百条作业同时到期，队列会被瞬间打满，
     * 反而看不清重放后究竟哪条又失败了。
     */
    private const BATCH_LIMIT = 200;

    public const HEARTBEAT_KEY = 'cccms:job:heartbeat';

    /**
     * 投递一条作业。
     *
     * @param array<string,mixed> $payload
     * @param array{queue?:string,delay?:int,max_attempts?:int,unique?:string|null,priority?:int} $options
     * @return int 作业 ID（幂等命中时返回既有作业的 ID）
     */
    public static function push(string $target, array $payload = [], array $options = []): int
    {
        // 提前校验：不合法直接拒绝，而不是投一条注定失败、还要重试三次的作业
        if (!class_exists($target) || !is_subclass_of($target, JobHandler::class)) {
            throw new ApiException(
                I18n::t('job.target_invalid', ['target' => $target]),
                ErrorCode::PARAM_INVALID
            );
        }

        $queue = (string)($options['queue'] ?? 'default');
        $delay = max(0, (int)($options['delay'] ?? 0));
        $maxAttempts = max(1, min(10, (int)($options['max_attempts'] ?? 3)));
        $unique = isset($options['unique']) && $options['unique'] !== ''
            ? mb_substr((string)$options['unique'], 0, 191)
            : null;

        if ($unique !== null) {
            $existing = Db::name(self::TABLE)->where('unique_key', $unique)->value('id');
            if ($existing) {
                return (int)$existing;
            }
        }

        // 身份快照：队列进程没有 `$request->user`，投递时不把「谁发起的」写进 payload，
        // 消费时就无法以发起者的数据范围重算。这里统一注入，消费端按它重建；
        // 已有值不覆盖，允许系统任务显式指定处理身份。
        if (!array_key_exists('_user_id', $payload)) {
            $payload['_user_id'] = DataScope::currentUser()?->id ?? 0;
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'queue'        => $queue,
            'target'       => $target,
            'payload'      => (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status'       => self::STATUS_PENDING,
            'attempts'     => 0,
            'max_attempts' => $maxAttempts,
            'available_at' => date('Y-m-d H:i:s', time() + $delay),
            'unique_key'   => $unique,
            'create_time'  => $now,
            'update_time'  => $now,
        ];

        try {
            return (int)Db::name(self::TABLE)->insertGetId($data);
        } catch (Throwable $e) {
            // 并发下另一个请求刚刚插入了同一个幂等键：唯一索引挡住了我们，返回对方那条
            if ($unique !== null) {
                $existing = Db::name(self::TABLE)->where('unique_key', $unique)->value('id');
                if ($existing) {
                    return (int)$existing;
                }
            }

            throw $e;
        }
    }

    /**
     * 按幂等键查一条**未结束**的作业（待执行 / 执行中 / 待重试）。
     *
     * 幂等键只在作业未结束时占用（结束时会置 NULL），所以查到就代表
     * 「队列里已经有一个同样的请求」。用于把高频操作合并成一次真实执行：
     * 调用方据此直接返回「已在队列中」，不再重复投递。
     *
     * @return array<string,mixed>|null
     */
    public static function findUnfinishedByUnique(string $unique): ?array
    {
        $unique = trim($unique);
        if ($unique === '') {
            return null;
        }

        $row = Db::name(self::TABLE)
            ->where('unique_key', $unique)
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_RUNNING, self::STATUS_RETRY])
            ->order('id', 'asc')
            ->find();

        return $row ?: null;
    }

    /**
     * 认领一条到期作业（返回 null 表示当前没有可执行的）。
     *
     * 用「行锁 + 再校验状态」而不是 `SKIP LOCKED`：多 worker 时同一行会被顺序认领，
     * 第二个拿不到（status 已不是 0/3），结果仍然正确。
     *
     * **按队列过滤**：`$queues` 非空表示只认领这些队列，`$exclude` 非空表示排除这些队列。
     * 两者都为空 = 任意队列（历史行为）。消费者进程用它们做隔离 —— 否则一个 10 分钟的
     * 导出会把同进程里排在后面的定时任务重试、终端命令全部堵住。
     *
     * **严格 FIFO**：只按 `id` 升序取，不看 `priority`。同一取任务池里先入队的先执行，
     * 任何业务都不能插到别人前面（跨队列插队正是「同步被复制饿住」的根因）。
     * `available_at > now` 的延迟 / 退避作业不参与，到期后按原 id 归位。
     *
     * @param string[] $queues 只认领的队列名
     * @param string[] $exclude 排除的队列名
     * @return array<string,mixed>|null
     */
    public static function reserve(array $queues = [], array $exclude = []): ?array
    {
        $now = date('Y-m-d H:i:s');

        try {
            Db::startTrans();

            $query = Db::name(self::TABLE)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_RETRY])
                ->where('available_at', '<=', $now);

            if ($queues !== []) {
                $query->whereIn('queue', $queues);
            }
            if ($exclude !== []) {
                $query->whereNotIn('queue', $exclude);
            }

            // 严格 FIFO：只按入队顺序（id）。priority 只是历史字段，不参与调度。
            $row = $query
                ->order('id', 'asc')
                ->lock(true)
                ->find();

            if (!$row) {
                Db::commit();

                return null;
            }

            $claimed = Db::name(self::TABLE)
                ->where('id', (int)$row['id'])
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_RETRY])
                ->update([
                    'status'      => self::STATUS_RUNNING,
                    'reserved_at' => $now,
                    // 记住持有者：慢作业要能被区分成「还活着」而不是「进程死了」
                    'runner'      => self::runnerId(),
                    'attempts'    => Db::raw('attempts + 1'),
                    'update_time' => $now,
                ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            Log::error('job: reserve failed: ' . $e->getMessage());

            return null;
        }

        if ($claimed !== 1) {
            return null;
        }

        $row['status'] = self::STATUS_RUNNING;
        $row['attempts'] = (int)$row['attempts'] + 1;
        // SELECT 拿到的是认领**前**的行：这两个字段是 UPDATE 才写进去的，必须同步回内存，
        // 否则调用方看到的 runner 是上一位持有者的（或空串）
        $row['runner'] = self::runnerId();
        $row['reserved_at'] = $now;

        return $row;
    }

    /**
     * 标记成功（终态）。
     *
     * @param array<string, mixed> $job
     */
    public static function complete(array $job, string $output, int $cost): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', (int)$job['id'])->update([
            'status'      => self::STATUS_DONE,
            'reserved_at' => null,
            'runner'      => '',
            'finished_at' => $now,
            'unique_key'  => null,
            'last_error'  => '',
            'update_time' => $now,
        ]);

        self::log((int)$job['id'], (int)$job['attempts'], 1, $cost, $output);
        self::notify($job, 'done');
    }

    /**
     * 标记失败：还有次数就按退避排下一次，用尽则进死信。
     *
     * 死信不自动删除 —— 它需要人看一眼原因，删了等于把问题藏起来。
     *
     * @param array<string, mixed> $job
     */
    public static function fail(array $job, string $error, int $cost): void
    {
        $now = date('Y-m-d H:i:s');
        $attempts = (int)$job['attempts'];
        $max = max(1, (int)($job['max_attempts'] ?? 3));
        $exhausted = $attempts >= $max;

        $data = [
            'status'      => $exhausted ? self::STATUS_DEAD : self::STATUS_RETRY,
            'reserved_at' => null,
            'runner'      => '',
            'last_error'  => mb_substr($error, 0, 500),
            'update_time' => $now,
        ];
        if ($exhausted) {
            $data['finished_at'] = $now;
            // 释放幂等槽位：同键可以重新投递（例如修完 bug 后补跑）
            $data['unique_key'] = null;
        } else {
            $data['available_at'] = date('Y-m-d H:i:s', time() + self::backoff($attempts));
        }

        Db::name(self::TABLE)->where('id', (int)$job['id'])->update($data);
        self::log((int)$job['id'], $attempts, 0, $cost, $error);
        self::notify($job, $exhausted ? 'dead' : 'retry');
    }

}
