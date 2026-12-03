<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use plugin\cccms\app\job\CrontabRetryJob;
use support\Log;
use support\Redis;
use think\facade\Db;
use Throwable;

/**
 * 定时任务执行器（调度进程、失败重试、「立即执行」共用）。
 *
 * 执行前会做一层**重叠保护**（`overlap`）与**超时判定**（`timeout`）：
 *   - 任务表里的 `running` / `running_at` 是运行锁。上一轮还没跑完时，
 *     `overlap=skip`（默认）直接跳过本次，`overlap=allow` 允许并发；
 *   - `timeout > 0` 且锁已超过该秒数，视为上一轮**卡死**：强制释放锁并写一条
 *     `status=3`（超时释放）的日志，然后继续本轮执行；
 *   - `timeout = 0`（不限）仍有兜底回收：锁残留（进程被强杀，finally 没跑到）
 *     超 {@see DEFAULT_STUCK_SECONDS} 或无持有凭证时同样强制释放，否则任务会
 *     从此每次调度都 overlap=skip、永远自愈不了。
 *
 * ⚠️ 已知限制：任务在调度进程**同一个进程内**执行，PHP 无法从外部强杀正在执行的调用，
 * 因此「超时」只能做到「解锁 + 留痕 + 让后续调度恢复」，不能真正中断卡住的代码。
 * 需要硬超时的任务请自行在代码里做分段/协作式检查，或改用独立进程执行。
 *
 * 执行结果状态码（`sys_crontab_log.status`）：
 *   1 = 成功 · 0 = 失败 · 2 = 跳过（上次未结束） · 3 = 超时释放
 */
final class CrontabRunner
{
    /** 跳过日志的写入节流（秒）：长任务每个调度周期都跳过，不节流会刷爆日志表 */
    private const SKIP_LOG_INTERVAL = 60;

    /**
     * `timeout = 0`（不限）时的兜底卡死阈值（秒）。
     *
     * 取 1 小时：内置任务单轮最长也就几分钟（批量任务 × 若干接口，curl 20s 超时），
     * 正常执行不会误伤；超 1 小时还持着锁的，无论真卡死还是进程被强杀后的残留，
     * 回收都是对的。执行时长确实需要更久的任务，请显式配置更大的 `timeout`。
     */
    public const DEFAULT_STUCK_SECONDS = 3600;

    /** @var array<int,int> 任务 id => 上次写「跳过」日志的时间 */
    private static array $lastSkipLog = [];

    /**
     * 纯执行（不做锁与超时判定），供需要自行控制调度时机的场景使用。
     *
     * **执行身份只由任务归属决定**（P1-2）：定时任务跑在平台进程里，而「立即执行」
     * 跑在操作者的请求里。若沿用 `request()->user`，同一个任务手动与定时会看到不同的
     * 数据范围、把数据写到不同租户。这里统一用「任务属主租户」执行：
     *   - 平台任务（`tenant_id = 0`）→ 平台身份；
     *   - 租户任务 → 以该租户身份，写入自动落到该租户。
     * 操作者身份只记在 `sys_crontab_log.source = manual` 上，不参与数据权限。
     *
     * @param array<string,mixed> $task
     * @return array{status:int,output:string,cost:int}
     */
    public static function run(array $task): array
    {
        return self::asOwner($task, static fn (): array => self::runTask($task));
    }

    /**
     * 以「无用户身份」执行一段代码。
     *
     * 行级范围不该取决于「谁点的立即执行」：cron 进程本来就没有用户，手动执行也必须一致，
     * 否则同一任务两条路径结果不同。try/finally 恢复，避免常驻进程把身份泄漏给后续请求。
     *
     * @param array<string,mixed> $task
     */
    private static function asOwner(array $task, callable $fn): mixed
    {
        return DataScope::runAs(null, static fn () => $fn());
    }

    /**
     * 真正的任务调用（身份已由 `run()` / `execute()` 固定）。
     *
     * @param array<string,mixed> $task
     * @return array{status:int,output:string,cost:int}
     */
    private static function runTask(array $task): array
    {
        $target = trim((string)$task['target']);
        $start  = microtime(true);
        $status = 1;

        if (!class_exists($target) || !is_subclass_of($target, CrontabTask::class)) {
            $status = 0;
            $output = '目标非法：必须是在代码中实现 CrontabTask 的类（' . $target . '）';
        } else {
            try {
                $params = $task['params'] ?? [];
                if (is_string($params)) {
                    $params = json_decode($params, true) ?: [];
                }
                /** @var CrontabTask $instance */
                $instance = new $target();
                $output = $instance->run(is_array($params) ? $params : []);
            } catch (Throwable $e) {
                $status = 0;
                /*
                 * 只回显 getMessage() 常常定位不到位置：PHP 自身的错误（warning 被转成异常）
                 * 的 message 是一句固定文本，例如 "Array to string conversion"，
                 * 光看它不知道是哪一行把数组当字符串用了。因此补上 file:line，
                 * 完整堆栈另写框架日志（避免把绝对路径与调用链塞进任务日志表）。
                 */
                $output = $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
                Log::error(
                    'crontab: task ' . $target . ' failed: ' . $e->getMessage()
                    . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString()
                );
            }
        }

        return [
            'status' => $status,
            'output' => (string)$output,
            'cost'   => (int)round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * 带重叠保护与超时判定地执行一次（**不写日志**，由调用方决定是否落库）。
     *
     * @param array<string,mixed> $task
     * @param string              $source cron / retry / manual
     * @return array{status:int,output:string,cost:int}
     */
    /**
     * 调度进程心跳键。
     *
     * 与「最近一次任务执行时间」是两个不同信号：任务全是每小时一次时，后者天然很旧，
     * 无法区分「调度进程死了」与「只是还没到点」。心跳年龄才是进程存活证据。
     */
    public const HEARTBEAT_KEY = 'cccms:crontab:heartbeat';

    /** 写一次心跳（由调度进程每秒调用）。失败不影响调度本身。 */
    public static function heartbeat(): void
    {
        try {
            Redis::setex(self::HEARTBEAT_KEY, 90, (string)time());
        } catch (Throwable) {
            // 心跳写失败不能中断调度
        }
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    public static function execute(array $task, int $now, string $source = 'cron'): array
    {
        // 认领 / 释放运行锁同样要落在任务属主租户下：平台账号手动执行租户任务时，
        // 若沿用操作者租户，锁会打在错误的租户行上（`sys_crontab` 参与租户隔离）。
        return self::asOwner($task, static fn (): array => self::executeWithLock($task, $now, $source));
    }

    /**
     * 认领 → 执行 → 释放锁（执行身份已由 `execute()` 固定）
     *
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private static function executeWithLock(array $task, int $now, string $source): array
    {
        $id       = (int)($task['id'] ?? 0);
        $overlap  = strtolower(trim((string)($task['overlap'] ?? 'skip')));
        $timeout  = (int)($task['timeout'] ?? 0);
        // 认领时刻同时是「持有凭证」：释放时要比对该值，避免把别人刚抢到的锁放掉
        $claimAt  = date('Y-m-d H:i:s', $now);
        $locked   = $overlap !== 'allow' && $id > 0;

        if ($locked) {
            $claimed = self::claim($task, $now, $timeout, $claimAt);
            if ($claimed !== '') {
                // 上一轮仍在运行：跳过；日志按分钟节流
                self::logSkip($task, $now, $claimed);

                return ['status' => 2, 'output' => $claimed, 'cost' => 0];
            }
        }

        try {
            return self::run($task);
        } finally {
            if ($locked) {
                self::release($id, $claimAt);
            }
        }
    }

    /**
     * 记录执行日志并更新任务的上次 / 下次执行时间。
     *
     * @param array<string,mixed>                      $task
     * @param array{status:int,output:string,cost:int} $result
     */
    public static function writeLog(array $task, array $result, int $now, string $source = 'cron'): void
    {
        // 日志与「上次 / 下次执行时间」同样归属任务所属租户：平台账号手动执行租户任务时，
        // 若按操作者租户写，日志会落到平台，与 cron 侧不一致。
        self::asOwner($task, static fn () => self::writeLogInner($task, $result, $now, $source));
    }

    /**
     * 只推进调度时间轴（**不写日志**）。
     *
     * 供「长任务投递到作业队列」的调度路径使用（`Crontab::dispatch()`）：
     * 长任务由队列进程执行，日志写在作业侧（`source = queue`，而 `writeLogInner()`
     * 只对 `source = cron` 推进时间轴），所以推进必须由调度侧在这里完成 ——
     * 否则 `next_run_time` 一直停在过去，每拍都会被 `dueSlot()` 当成「欠了一轮」。
     *
     * 身份同样切到任务属主租户：`sys_crontab` 参与租户隔离，用平台身份更新租户任务行会落空。
     *
     * @param array<string,mixed> $task
     * @param int                 $slot 本轮「本该跑」的时刻（补跑时是历史时刻）
     */
    public static function scheduleNext(array $task, int $slot): void
    {
        if ((int)($task['id'] ?? 0) <= 0) {
            return;
        }

        self::asOwner($task, static function () use ($task, $slot): void {
            try {
                $next = CronMatcher::nextRunTime((string)$task['expression'], $slot);
                Db::name('crontab')->where('id', (int)$task['id'])->update([
                    'last_run_time' => date('Y-m-d H:i:s', $slot),
                    'next_run_time' => $next ? date('Y-m-d H:i:s', $next) : null,
                ]);
            } catch (Throwable $e) {
                Log::error('crontab: schedule next failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * 真正的落库（身份已由 `writeLog()` 固定）
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $task
     */
    private static function writeLogInner(array $task, array $result, int $now, string $source): void
    {
        try {
            self::insertLog($task, $result, $now, $source);

            // 只有「正常 cron 调度」才推进 last/next run 时间轴；
            // 重试 / 手动执行是独立动作，不扰动任务的调度时间（严格独立的重试队列）。
            if ($source === 'cron' && !empty($task['id'])) {
                $next = CronMatcher::nextRunTime((string)$task['expression'], $now);
                Db::name('crontab')->where('id', (int)$task['id'])->update([
                    'last_run_time' => date('Y-m-d H:i:s', $now),
                    'next_run_time' => $next ? date('Y-m-d H:i:s', $next) : null,
                ]);
            }
        } catch (Throwable $e) {
            // 日志写入失败不影响任务本身
            Log::error('crontab: write log failed: ' . $e->getMessage());
        }
    }

    /**
     * 失败后投递一次**延迟作业**作为重试（与 cron 调度解耦）。
     *
     * 语义：`retry_times = N` 表示「失败后再试 N 次」，所以总执行次数最多 N + 1。
     * `attempt` 是本次重试的序号（cron 首次失败 = 1，重试再失败 = 上一次 + 1），
     * 超过 `retry_times` 就不再投递。
     *
     * 为什么用作业而不是「表 + 轮询」：延迟由作业表的 `available_at` 表达，
     * 消费进程 1 秒 tick 到期即取，不需要调度进程再扫一张表；失败还有死信可看、可重试。
     *
     * 幂等键 `crontab-retry:{任务}:{第几次}`：每秒触发的任务若连续失败，
     * 旧实现会往重试表里插一堆同一轮的重试行（同一时刻连环重试）；现在同一轮只留一条。
     *
     * @param array<string,mixed> $task
     */
    public static function enqueueRetry(array $task, int $now, int $attempt): void
    {
        $id = (int)($task['id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        $times = max(0, (int)($task['retry_times'] ?? 0));
        if ($times === 0 || $attempt < 1 || $attempt > $times) {
            return;
        }

        try {
            $interval = max(1, (int)($task['retry_interval'] ?? 60));
            JobQueue::push(
                CrontabRetryJob::class,
                ['crontab_id' => $id, 'attempt' => $attempt],
                [
                    'queue'        => 'crontab',
                    'delay'        => $interval,
                    // 进程被 kill 时让作业框架重跑「同一轮重试」（attempt 固定在 payload 里，
                    // 不会多消耗任务的 retry_times）；任务本身返回失败时不抛异常，不占这三次。
                    'max_attempts' => 3,
                    'unique'       => 'crontab-retry:' . $id . ':' . $attempt,
                ]
            );
        } catch (Throwable $e) {
            Log::error('crontab: enqueue retry failed: ' . $e->getMessage());
        }
    }

    /**
     * 取一个启用且未删除的任务（重试作业消费用）。
     *
     * 放在这里而不是调度进程里：作业消费进程也要用**同一份**判定 ——
     * 任务被停用 / 删进回收站后，排队的重试应当直接作废，而不是继续跑。
     *
     * @return array<string,mixed>|null
     */
    public static function findEnabled(int $id): ?array
    {
        $task = SoftDelete::apply(Db::name('crontab'))->where('id', $id)->where('status', 1)->find();

        return $task ?: null;
    }

    /**
     * 任务是否正被「上一轮」持有运行锁（且没到卡死阈值）。
     *
     * 供**长任务投递前**做一次预检：`overlap=skip` 时锁还没放，投出去也只会在作业侧
     * `execute()` 抢锁失败、记一条「上次执行尚未结束」的跳过日志 —— 一轮比调度周期长
     * 的任务会让日志被这种注定跳过的记录淹没，看起来像「任务没同步」。预检之后这些
     * 拍子直接不投递，日志只剩真实执行。
     *
     * 卡死（超过 timeout，或 running_at 为空的历史残留）**不算忙**：那种锁必须投递出去，
     * 由 {@see claim()} 强制释放并写 `status=3` 的留痕，否则任务会永远被残留锁卡住。
     *
     * @param array<string,mixed> $task 含 running / running_at / timeout 的任务行
     */
    public static function isBusy(array $task, int $now): bool
    {
        if ((int)($task['running'] ?? 0) !== 1) {
            return false;
        }

        $holdingAt = strtotime((string)($task['running_at'] ?? '')) ?: 0;

        // 与抢锁时的判定同一套：不忙的定义必须和「不会被跳过」一致，否则会漏投或空投
        return !self::isStuck((int)($task['timeout'] ?? 0), $holdingAt, $now);
    }

    /**
     * 尝试获取运行锁（**原子 CAS**）。
     *
     * 早先是「先 SELECT 看 running，再 UPDATE 置 1」，两步之间存在窗口：两台机器
     * 同时读到 0 就都会认为"没人在跑"，于是同一个任务被并发执行两次
     * （重复拉三方接口 / 重复发通知 / 重复写业务表）。这里改成
     * `UPDATE ... WHERE running = 0` 的单语句抢锁，由数据库行锁保证只有一个能成功。
     *
     * 卡死释放同样带 `running_at` 条件：只有"我读到的那个持有者"才能被释放，
     * 不会误放别人刚抢到的锁。
     *
     * @param string $claimAt 本次认领时刻（同时作为持有凭证，释放时比对）
     * @param array<string, mixed> $task
     * @return string 空串 = 获取成功；非空 = 跳过原因
     */
    private static function claim(array $task, int $now, int $timeout, string $claimAt): string
    {
        $id      = (int)$task['id'];
        $columns = ['running' => 1, 'running_at' => $claimAt];

        // 1) 原子抢锁：只有一个节点能让 affected rows = 1
        if (self::casRunning($id, 0, $columns) > 0) {
            return '';
        }

        $row = Db::name('crontab')->where('id', $id)->field('running,running_at')->find();
        if ($row === null) {
            // 任务行被删了：不阻塞，交给后续逻辑处理
            return '';
        }
        if ((int)$row['running'] === 0) {
            // 上一轮刚好结束（并发释放）：再抢一次，仍失败就按"正在运行"跳过
            return self::casRunning($id, 0, $columns) > 0
                ? ''
                : self::skipReason(0, 0);
        }

        $holdingAt = strtotime((string)($row['running_at'] ?? '')) ?: 0;
        if (!self::isStuck($timeout, $holdingAt, $now)) {
            return self::skipReason($holdingAt, $now);
        }

        // 2) 卡死：带 running_at 条件强制释放（只放"我看到的那个持有者"）。
        //    running_at 为 NULL 的无凭证行要用 whereNull 匹配：`where('running_at', '')`
        //    在 MySQL 里匹配不到 NULL，这类残留锁连强制释放都释放不掉
        $releaseQuery = Db::name('crontab')
            ->where('id', $id)
            ->where('running', 1);
        if ((string)($row['running_at'] ?? '') === '') {
            $releaseQuery->whereNull('running_at');
        } else {
            $releaseQuery->where('running_at', (string)$row['running_at']);
        }
        $released = $releaseQuery->update(['running' => 0, 'running_at' => null]);
        if ($released === 0) {
            // 期间被别人接管 / 已自行释放：本轮不再抢，避免双跑
            return self::skipReason($holdingAt, $now);
        }

        // 留痕文案区分「配置的超时」与「timeout=0 的兜底回收」：运维看到兜底回收
        // 就知道这条任务没配 timeout，残留锁是靠兜底阈值自愈的
        $limit   = $timeout > 0 ? $timeout : self::DEFAULT_STUCK_SECONDS;
        $byWhat  = $timeout > 0 ? '任务配置的超时' : '兜底阈值';
        self::insertLog(
            $task,
            ['status' => 3, 'output' => sprintf('上次执行超过 %d 秒（%s）仍未结束，已强制释放运行锁', $limit, $byWhat), 'cost' => 0],
            $now,
            'timeout'
        );

        // 3) 释放后立刻用同一凭证重新认领
        return self::casRunning($id, 0, $columns) > 0
            ? ''
            : self::skipReason($holdingAt, $now);
    }

    /**
     * 上一轮的锁是否该按「卡死」回收。
     *
     * `timeout = 0`（不限）**不能**理解为真的永不回收：调度进程被强杀（Windows 下
     * `windows.php` 的 monitor 一改文件就 `taskkill /F /T` 整组重启）、进程崩溃 / 断电，
     * `executeWithLock` 的 finally 都没机会跑，`running=1` 残留在库里 ——
     * 没有兜底的话，这条任务从此每次调度都 overlap=skip，表现就是"一直卡到跳过"。
     *
     * @param int $timeout   任务配置的超时秒数（0 = 不限，用兜底阈值）
     * @param int $holdingAt 锁持有开始时间（0 = 无凭证，见下）
     */
    private static function isStuck(int $timeout, int $holdingAt, int $now): bool
    {
        if ($holdingAt <= 0) {
            // 无凭证锁（running=1 且 running_at 为空）：release 按凭证比对，
            // 任何持有者都释放不掉它，只能是历史残留 —— 直接回收
            return true;
        }

        $limit = $timeout > 0 ? $timeout : self::DEFAULT_STUCK_SECONDS;

        return ($now - $holdingAt) >= $limit;
    }

    /**
     * overlap=skip 的跳过原因，附上锁已持有多久。
     *
     * 残留锁（进程被强杀，finally 没跑到）会显示「已持有 N 小时」，
     * 正在慢跑的任务是「已持有几十秒 / 几分钟」—— 不用再猜是哪种情况。
     */
    private static function skipReason(int $holdingAt, int $now): string
    {
        if ($holdingAt > 0 && $now >= $holdingAt) {
            $seconds = $now - $holdingAt;
            $held    = $seconds >= 60
                ? sprintf('%d 分钟', (int)round($seconds / 60))
                : sprintf('%d 秒', $seconds);

            return sprintf('上次执行尚未结束（已持有 %s），本次跳过（overlap=skip）', $held);
        }

        return '上次执行尚未结束，本次跳过（overlap=skip）';
    }

    /**
     * `UPDATE ... WHERE running = ?` 的 CAS，返回受影响行数。
     *
     * 独立成方法是为了让"只在这里改变 running"这件事在代码上可见 ——
     * 任何 `->update(['running' => ...])` 不带条件的写法都会重新打开并发窗口。
     *
     * 结果随数据库行状态变化，同样参数可返回不同行数，故标记 impure
     * （否则静态分析会复用上一次调用结果，把重试判定误判成恒 false）。
     *
     * @param array<string,mixed> $columns
     * @phpstan-impure
     */
    private static function casRunning(int $id, int $expect, array $columns): int
    {
        return (int)Db::name('crontab')
            ->where('id', $id)
            ->where('running', $expect)
            ->update($columns);
    }

    /**
     * 释放运行锁。
     *
     * 必须比对 `running_at`：卡死释放后任务可能已被另一个节点重新认领，
     * 此时原先的持有者跑完 finally 若无条件置 0，会把新持有者的锁放掉。
     */
    private static function release(int $id, string $claimAt): void
    {
        try {
            Db::name('crontab')
                ->where('id', $id)
                ->where('running', 1)
                ->where('running_at', $claimAt)
                ->update(['running' => 0, 'running_at' => null]);
        } catch (Throwable $e) {
            Log::error('crontab: release lock failed: ' . $e->getMessage());
        }
    }

    /**
     * 跳过日志按任务节流，避免「每秒任务 + 长执行」把日志表刷爆
     *
     * @param array<string, mixed> $task
     */
    private static function logSkip(array $task, int $now, string $reason): void
    {
        $id   = (int)($task['id'] ?? 0);
        $last = self::$lastSkipLog[$id] ?? 0;
        if ($now - $last < self::SKIP_LOG_INTERVAL) {
            return;
        }
        self::$lastSkipLog[$id] = $now;

        try {
            self::insertLog($task, ['status' => 2, 'output' => $reason, 'cost' => 0], $now, 'cron');
        } catch (Throwable $e) {
            Log::error('crontab: write skip log failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array{status:int,output:string,cost:int} $result
     *
     * @param array<string, mixed> $task
     */
    private static function insertLog(array $task, array $result, int $now, string $source): void
    {
        Db::name('crontab_log')->insert([
            'crontab_id' => (int)($task['id'] ?? 0),
            'name'       => (string)($task['name'] ?? ''),
            'status'     => (int)$result['status'],
            'source'     => $source,
            'output'     => mb_substr((string)$result['output'], 0, 2000),
            'cost'       => (int)$result['cost'],
            'run_time'   => date('Y-m-d H:i:s', $now),
        ]);
    }
}
