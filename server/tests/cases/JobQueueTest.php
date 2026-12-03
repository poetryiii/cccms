<?php

declare(strict_types=1);

use plugin\cccms\app\job\ExportJob;
use plugin\cccms\app\logic\JobLogic;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\ExportTask;
use plugin\cccms\support\JobHandler;
use plugin\cccms\support\JobQueue;
use think\facade\Db;

/**
 * 测试用作业目标：只回显参数、不产生副作用。
 *
 * 万一真实 worker 在这期间消费到测试作业，也只是返回一段字符串并标记成功，
 * 不会碰任何业务数据。
 */
final class JobQueueItestProbe implements JobHandler
{
    public function handle(array $payload): string
    {
        return 'probe:' . (string)($payload['mark'] ?? '');
    }
}

/**
 * F5：异步作业队列（投递 / 幂等 / 认领 / 成功 / 退避重试 / 死信 / 崩溃回收）
 * 与第一个真实消费者 `ExportJob`。
 *
 * 重点回归两条**容易被悄悄改坏**的语义：
 * 1. `attempts` 在**认领时**就 +1（进程被 kill 也不会无限重跑）；
 * 2. 导出生成失败时任务回退「待处理」并抛异常交给作业重试，而不是当场定死「失败」。
 *
 * 需要真实 MySQL（`sys_job` / `sys_job_log` / `sys_export_task`）。
 */
return static function (): void {
    suite('异步作业队列（F5）');

    $queue  = 'jobq-itest';
    $userId = 99999;

    /**
     * 本机是否跑着常驻队列进程（`plugin/cccms/process/Queue`）。
     *
     * 它会同时认领到期作业、回收过期作业 —— 也就是**和别人共用同一个全局队列**：
     * 涉及「队列里现在有几条某状态」的断言在它活着时必然随机，只能让路（校验最终收敛）。
     * 心跳取不到（Redis 不可用 / 从没跑过 worker）一律按「没有常驻进程」处理，断言保持严格。
     */
    $liveConsumer = (static function (): bool {
        try {
            $age = JobQueue::stats()['heartbeat_age'] ?? null;

            return $age !== null && (int)$age < JobQueue::STALE_SECONDS;
        } catch (Throwable) {
            return false;
        }
    })();

    $cleanupJobs = static function () use ($queue): void {
        $ids = Db::name(JobQueue::TABLE)->where('queue', $queue)->column('id');
        if ($ids !== []) {
            Db::name(JobQueue::LOG_TABLE)->whereIn('job_id', $ids)->delete();
        }
        Db::name(JobQueue::TABLE)->where('queue', $queue)->delete();
    };

    $cleanupExports = static function () use ($userId): void {
        foreach (Db::name('export_task')->where('user_id', $userId)->select()->toArray() as $row) {
            if (($row['file_path'] ?? '') !== '') {
                @unlink(base_path() . '/runtime/' . $row['file_path']);
            }
        }
        Db::name('export_task')->where('user_id', $userId)->delete();
    };

    /** 投递一条指向测试 target 的作业 */
    $push = static function (array $payload, array $options = []) use ($queue): int {
        return JobQueue::push(JobQueueItestProbe::class, $payload, $options + [
            'queue'        => $queue,
            'max_attempts' => 3,
        ]);
    };

    /**
     * 认领到指定作业。
     *
     * 库里若还有别的可执行作业（上一次用例残留 / 真实环境），reserve() 可能先拿到它们：
     * 原样退回待执行（attempts 减回认领时 +1 的那次），避免误伤真实数据。
     *
     * 本机有常驻队列进程时，刚投递的作业可能在 reserve() 之前就被它认领走：这是**环境**问题
     * 而不是状态机坏了（同一条作业只允许被一人认领），所以跳过本用例而不是报红。
     */
    $claim = static function (int $id) use ($liveConsumer): array {
        for ($i = 0; $i < 50; $i++) {
            $job = JobQueue::reserve();
            if ($job === null) {
                break;
            }
            if ((int)$job['id'] === $id) {
                return $job;
            }
            Db::name(JobQueue::TABLE)->where('id', (int)$job['id'])->update([
                'status'      => JobQueue::STATUS_PENDING,
                'reserved_at' => null,
                'attempts'    => Db::raw('attempts - 1'),
            ]);
        }

        if ($liveConsumer) {
            skipTest("本机常驻队列进程已认领作业 #{$id}，无法独占验证认领语义（停掉 worker 后重跑即可覆盖）");
        }

        fail('没有认领到刚投递的作业 #' . $id . '（数据库里积压了别的作业？）');
    };

    test('投递：目标必须是 JobHandler，否则直接拒绝（不投一条注定失败的作业）', function (): void {
        try {
            JobQueue::push('stdClass', [], ['queue' => 'jobq-itest-invalid']);
            fail('非法目标应抛异常，但没有抛');
        } catch (ApiException $e) {
            contains('JobHandler', $e->getMessage(), '应说明目标必须实现 JobHandler');
            same(ErrorCode::PARAM_INVALID, $e->getCode(), '非法目标应是 422');
        }
    });

    test('幂等键：同一 unique 只入队一条，重复投递返回既有 id', function () use ($push, $queue, $cleanupJobs): void {
        try {
            // 延后到期：本机若有常驻 worker，立即到期的作业会被它认领，这里就读不到「待执行」了
            $first  = $push(['mark' => 'a'], ['unique' => $queue . ':dup', 'delay' => 3600]);
            $second = $push(['mark' => 'b'], ['unique' => $queue . ':dup']);

            same($first, $second, '同幂等键应返回同一作业 id');
            same(1, (int)Db::name(JobQueue::TABLE)->where('queue', $queue)->count(), '同幂等键只应落一行');

            $row = Db::name(JobQueue::TABLE)->where('id', $first)->find();
            same(JobQueue::STATUS_PENDING, (int)$row['status'], '新作业应为待执行');
            same(3, (int)$row['max_attempts'], 'max_attempts 应落库');
            $payload = json_decode((string)$row['payload'], true);
            same('a', $payload['mark'] ?? null, 'payload 应是首次投递的参数');
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('认领 → 成功：0 → 1 → 2，完成后释放幂等槽位', function () use ($push, $queue, $claim, $cleanupJobs): void {
        try {
            $id  = $push(['mark' => 'ok'], ['unique' => $queue . ':ok']);
            $job = $claim($id);

            same(JobQueue::STATUS_RUNNING, (int)$job['status'], '认领后应为执行中');
            same(1, (int)$job['attempts'], '认领时就该 +1 次尝试（进程被 kill 也算一次）');

            JobQueue::complete($job, 'done', 12);

            $row = Db::name(JobQueue::TABLE)->where('id', $id)->find();
            same(JobQueue::STATUS_DONE, (int)$row['status'], '完成后应为成功');
            ok($row['unique_key'] === null, '成功后应释放幂等槽位');
            ok($row['finished_at'] !== null, '成功应写结束时间');

            $logs = JobQueue::logs($id);
            same(1, count($logs), '应写一条执行日志');
            same(1, (int)$logs[0]['status'], '执行日志应为成功');
            contains('done', (string)$logs[0]['output'], '执行日志应记录输出');
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('失败：还有次数进「失败待重试」并退避，用尽进死信并释放幂等槽位', function () use ($push, $queue, $claim, $cleanupJobs): void {
        try {
            $id  = $push([], ['unique' => $queue . ':retry', 'max_attempts' => 2]);
            $job = $claim($id);

            $before = time();
            JobQueue::fail($job, '第一次失败', 5);

            $row = Db::name(JobQueue::TABLE)->where('id', $id)->find();
            same(JobQueue::STATUS_RETRY, (int)$row['status'], '还有余额应进失败待重试');
            ok($row['unique_key'] !== null, '未结束前应保留幂等槽位');
            // 与「失败前的时刻」比较，避免秒边界导致的偶发失败
            ok(strtotime((string)$row['available_at']) >= $before + 5, '应退避到未来再执行');
            contains('第一次失败', (string)$row['last_error'], '失败原因应落库');

            // 模拟第二次尝试也用尽：认领后 attempts 已到上限
            Db::name(JobQueue::TABLE)->where('id', $id)->update([
                'status'      => JobQueue::STATUS_RUNNING,
                'attempts'    => 2,
                'reserved_at' => date('Y-m-d H:i:s'),
            ]);
            JobQueue::fail(['id' => $id, 'attempts' => 2, 'max_attempts' => 2], '第二次失败', 7);

            $dead = Db::name(JobQueue::TABLE)->where('id', $id)->find();
            same(JobQueue::STATUS_DEAD, (int)$dead['status'], '次数用尽应进死信');
            ok($dead['unique_key'] === null, '死信应释放幂等槽位（修好后可重新投递）');
            ok($dead['finished_at'] !== null, '死信应写结束时间');
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('人工重试：重置 attempts 回到待执行；已完成的不允许重试', function () use ($push, $claim, $cleanupJobs, $liveConsumer): void {
        try {
            $id = $push([]);

            $job = $claim($id);
            JobQueue::fail($job, 'boom', 3);
            JobQueue::retry($id);

            $row = Db::name(JobQueue::TABLE)->where('id', $id)->find();
            // retry() 把作业改成立即可执行：本机若有常驻 worker，它可能已经抢走并跑完了
            if ($liveConsumer && (int)$row['status'] !== JobQueue::STATUS_PENDING) {
                skipTest("本机常驻队列进程已认领重试后的作业 #{$id}，无法验证「回到待执行」");
            }

            same(JobQueue::STATUS_PENDING, (int)$row['status'], '重试后应回到待执行');
            same(0, (int)$row['attempts'], '重试应重置尝试次数');
            same('', (string)$row['last_error'], '重试应清空失败原因');

            $again = $claim($id);
            JobQueue::complete($again, 'ok', 1);

            try {
                JobQueue::retry($id);
                fail('已完成的作业重试应抛异常，但没有抛');
            } catch (ApiException $e) {
                same(ErrorCode::PARAM_INVALID, $e->getCode(), '已完成应拒绝重试（422）');
            }
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('崩溃回收：执行中过期后有名额回待执行，没名额进死信', function () use ($queue, $cleanupJobs, $liveConsumer): void {
        $stale = date('Y-m-d H:i:s', time() - JobQueue::STALE_SECONDS - 60);

        $insert = static function (int $attempts, int $max) use ($queue, $stale): int {
            return (int)Db::name(JobQueue::TABLE)->insertGetId([
                'queue'        => $queue,
                'target'       => JobQueueItestProbe::class,
                'payload'      => '{}',
                'status'       => JobQueue::STATUS_RUNNING,
                'attempts'     => $attempts,
                'max_attempts' => $max,
                'available_at' => $stale,
                'reserved_at'  => $stale,
            ]);
        };

        try {
            $alive = $insert(1, 3);
            $dead  = $insert(3, 3);

            $recovered = JobQueue::recoverStale();

            $aliveRow = Db::name(JobQueue::TABLE)->where('id', $alive)->find();
            $deadRow  = Db::name(JobQueue::TABLE)->where('id', $dead)->find();

            // 死信是终态：无论谁先回收，结果都必须收敛到「死信」
            same(JobQueue::STATUS_DEAD, (int)$deadRow['status'], '次数用尽应进死信，不能无限重跑');

            if ($liveConsumer) {
                // 常驻进程可能抢在本次调用前就回收/认领了它：返回值不可作为判据，
                // 只校验核心不变量 —— 过期执行中的作业不会被永久卡在执行中
                $stuck = (int)$aliveRow['status'] === JobQueue::STATUS_RUNNING
                    && (string)$aliveRow['reserved_at'] <= $stale;
                ok(!$stuck, '过期执行中不能被永久卡在执行中（应有进程回收它）');
            } else {
                ok($recovered >= 2, '应回收至少 2 个过期作业');
                same(JobQueue::STATUS_PENDING, (int)$aliveRow['status'], '还有余额应回待执行续跑');
                ok($aliveRow['reserved_at'] === null, '回收后应清空认领时间');
            }
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('ExportJob：按 task_id 生成归档，重复执行只生成一次', function () use ($userId, $cleanupExports): void {
        try {
            $id  = ExportTask::create('log', [], $userId);
            $out = (new ExportJob())->handle(['task_id' => $id]);
            contains('已生成', $out, '首次执行应报告生成完成');

            $task = Db::name('export_task')->where('id', $id)->find();
            same(ExportTask::STATUS_DONE, (int)$task['status'], '作业执行后任务应为完成');
            ok(is_file(base_path() . '/runtime/' . $task['file_path']), '归档文件应已生成');

            ok(ExportTask::run($id) === false, '已结束的任务再执行应返回 false（不算失败）');
            contains('跳过', (new ExportJob())->handle(['task_id' => $id]), '重复执行应提示跳过而不是重复生成');
        } finally {
            $cleanupExports();
        }
    }, true);

    test('ExportJob：缺少 task_id 抛异常（进重试/死信，而不是静默成功）', function (): void {
        try {
            (new ExportJob())->handle([]);
            fail('缺少 task_id 应抛异常，但没有抛');
        } catch (InvalidArgumentException $e) {
            contains('task_id', $e->getMessage(), '异常应说明缺的是 task_id');
        }
    });

    test('导出失败：任务回退待处理并抛异常，交给作业退避重试', function () use ($userId, $cleanupExports): void {
        try {
            $id = ExportTask::create('__itest_unknown__', [], $userId);

            try {
                ExportTask::run($id);
                fail('未知导出类型应抛异常，但没有抛');
            } catch (ApiException $e) {
                contains('导出类型', $e->getMessage(), '应报未知导出类型');
            }

            $task = Db::name('export_task')->where('id', $id)->find();
            same(
                ExportTask::STATUS_PENDING,
                (int)$task['status'],
                '作业路径失败应回退待处理（让重试 / cron / 下载补生成接手），而不是定死失败'
            );
            ok((string)$task['error'] !== '', '失败原因应落库');
        } finally {
            $cleanupExports();
        }
    }, true);

    test('任务中心：列表筛选 / 统计 / 执行日志 / 删除限制', function () use ($push, $queue, $cleanupJobs): void {
        try {
            // 这条必须是「待执行」且**不能被抢走**：本机若有常驻 worker（plugin/cccms/process/Queue），
            // 投一条立即到期的作业会在毫秒级被认领成「执行中」，下面按状态筛 0 就会变成 0 条；
            // 延后到期可以让它长时间停在待执行，读到的是稳定的状态位。
            $pendingId = $push(['mark' => 'p'], ['unique' => $queue . ':list-p', 'delay' => 3600]);
            // 同理：这条要由用例自己标成功，先被别人跑掉就会多出一条执行日志
            $doneId    = $push(['mark' => 'd'], ['unique' => $queue . ':list-d', 'delay' => 3600]);
            // 这条用例只验证「读模型」，不重复走认领：直接按 id 落成成功（状态机本身另有用例覆盖）
            JobQueue::complete(['id' => $doneId, 'attempts' => 1], 'ok', 3);

            $page = JobLogic::paginate(['queue' => $queue, 'page' => 1, 'limit' => 20]);
            same(2, $page['total'], '按队列筛选应命中 2 条');

            $done = null;
            foreach ($page['list'] as $item) {
                if ($item['id'] === $doneId) {
                    $done = $item;
                }
            }
            ok($done !== null, '列表应包含已完成的作业');
            same('JobQueueItestProbe', $done['target_label'], '目标应下发短类名');
            same('d', $done['payload']['mark'] ?? null, 'payload 应解码成数组');

            same(1, JobLogic::paginate(['queue' => $queue, 'status' => '0'])['total'], '按状态筛选只应命中待执行那条');

            $stats = JobLogic::stats();
            ok($stats['total'] >= 2, '统计总数应包含本用例作业');
            ok(in_array($queue, $stats['queues'], true), '统计应带出队列名供筛选下拉使用');

            $logs = JobLogic::logs($doneId);
            same($doneId, (int)$logs['job']['id'], '日志接口应带出作业本身');
            same(1, count($logs['list']), '完成过一次应有 1 条执行日志');

            try {
                JobLogic::logs(999999999);
                fail('不存在的作业应抛异常');
            } catch (ApiException $e) {
                same(ErrorCode::NOT_FOUND, $e->getCode(), '不存在的作业应是 404');
            }

            try {
                JobLogic::remove([$pendingId]);
                fail('待执行作业不应被删除，但没有抛异常');
            } catch (ApiException $e) {
                same(ErrorCode::PARAM_INVALID, $e->getCode(), '未结束的作业应拒绝删除（422）');
            }

            same(1, JobLogic::remove([$doneId]), '已完成的作业可以删除');
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('批量重放：只打回可重放的，已完成与不存在都算跳过', function () use ($queue): void {
        requireTable('sys_job');

        $makeJob = static function (int $status, int $attempts) use ($queue): int {
            return (int)Db::name(JobQueue::TABLE)->insertGetId([
                'queue'        => $queue,
                'target'       => JobQueueItestProbe::class,
                'payload'      => '{}',
                'status'       => $status,
                'attempts'     => $attempts,
                'max_attempts' => 3,
                'available_at' => date('Y-m-d H:i:s'),
                'last_error'   => $status === JobQueue::STATUS_DEAD ? 'boom' : '',
            ]);
        };

        // 事务里改，跑完回滚：不碰真实数据，也不受常驻 worker 抢作业的影响
        Db::startTrans();
        try {
            $deadId    = $makeJob(JobQueue::STATUS_DEAD, 3);
            $doneId    = $makeJob(JobQueue::STATUS_DONE, 1);
            $missingId = $deadId + 100000;

            $result = JobQueue::batchRetry([$deadId, $doneId, $missingId]);

            same(1, $result['retried'], '只该重放那条死信');
            same(2, $result['skipped'], '已完成与不存在都应计入跳过');

            $dead = Db::name(JobQueue::TABLE)->where('id', $deadId)->find();
            same(JobQueue::STATUS_PENDING, (int)$dead['status'], '死信应回到待执行');
            same(0, (int)$dead['attempts'], '尝试次数应清零');
            same('', (string)$dead['last_error'], '失败原因应清空');
            ok($dead['reserved_at'] === null, '应清空认领时间（否则可能被当成执行中回收）');

            $done = Db::name(JobQueue::TABLE)->where('id', $doneId)->find();
            same(JobQueue::STATUS_DONE, (int)$done['status'], '已完成的作业不该被动');
        } finally {
            Db::rollback();
        }
    }, true);

    test('批量重放：一条都不可重放时明确报错，而不是回「成功 0 条」', function () use ($queue): void {
        requireTable('sys_job');

        Db::startTrans();
        try {
            $doneId = (int)Db::name(JobQueue::TABLE)->insertGetId([
                'queue'        => $queue,
                'target'       => JobQueueItestProbe::class,
                'payload'      => '{}',
                'status'       => JobQueue::STATUS_DONE,
                'attempts'     => 1,
                'max_attempts' => 3,
                'available_at' => date('Y-m-d H:i:s'),
            ]);

            try {
                JobLogic::batchRetry([$doneId]);
                fail('全部不可重放时应拒绝，但没有抛异常');
            } catch (ApiException $e) {
                same(ErrorCode::PARAM_INVALID, $e->getCode(), '全部不可重放应是 422');
                same('选中的作业都已结束或不存在，没有可重放的', $e->getMessage(), '应给出可读原因');
            }
        } finally {
            Db::rollback();
        }
    }, true);

    test('批量重放：空选择在队列层按 0 条处理，在逻辑层明确拒绝', function (): void {
        same(['retried' => 0, 'skipped' => 0], JobQueue::batchRetry([]), '空选择不该抛异常，按 0 条处理');

        try {
            JobLogic::batchRetry([]);
            fail('空选择应拒绝，但没有抛异常');
        } catch (ApiException $e) {
            same(ErrorCode::PARAM_INVALID, $e->getCode(), '空选择应是 422（提示先勾选）');
        }
    });

    test('批量重放：超过单批上限只处理前面的，其余计入跳过', function () use ($queue): void {
        requireTable('sys_job');

        // 与 JobQueue::BATCH_LIMIT 一致；改常量时这里要同步，否则「一次最多 200 条」的承诺会悄悄漂移
        $limit = 200;
        $q     = $queue . '-replay-limit';

        Db::startTrans();
        try {
            $rows = [];
            for ($i = 1; $i <= $limit + 1; $i++) {
                $rows[] = [
                    'queue'        => $q,
                    'target'       => JobQueueItestProbe::class,
                    'payload'      => '{}',
                    'status'       => JobQueue::STATUS_DEAD,
                    'attempts'     => 3,
                    'max_attempts' => 3,
                    'available_at' => date('Y-m-d H:i:s'),
                    'last_error'   => 'boom',
                ];
            }
            Db::name(JobQueue::TABLE)->insertAll($rows);

            $ids = array_map('intval', Db::name(JobQueue::TABLE)->where('queue', $q)->order('id')->column('id'));
            same($limit + 1, count($ids), '夹具应有 ' . ($limit + 1) . ' 条死信');

            $result = JobQueue::batchRetry($ids);

            same($limit, $result['retried'], '只处理前 ' . $limit . ' 条');
            same(1, $result['skipped'], '超出的那条应计入跳过');

            $overflow = Db::name(JobQueue::TABLE)->where('id', end($ids))->find();
            same(JobQueue::STATUS_DEAD, (int)$overflow['status'], '超出上限的那条不该被动');
        } finally {
            Db::rollback();
        }
    }, true);

    test('队列隔离：白名单只认领指定队列，黑名单跳过指定队列', function () use ($push, $queue, $liveConsumer): void {
        if ($liveConsumer) {
            skipTest('本机常驻队列进程会抢走作业，无法独占验证队列隔离（停掉 worker 后重跑即可覆盖）');
        }

        $queueA = $queue . '-a';
        $queueB = $queue . '-b';

        // 退回待执行：换一个队列名，避免下一轮又被自己认领
        $release = static function (array $job) use ($queueB): void {
            Db::name(JobQueue::TABLE)->where('id', (int)$job['id'])->update([
                'status'       => JobQueue::STATUS_PENDING,
                'reserved_at'  => null,
                'runner'       => '',
                'queue'        => $queueB,
                'available_at' => date('Y-m-d H:i:s', time() + 3600),
                'attempts'     => Db::raw('attempts - 1'),
            ]);
        };

        $cleanup = static function () use ($queueA, $queueB): void {
            $ids = Db::name(JobQueue::TABLE)->whereIn('queue', [$queueA, $queueB])->column('id');
            if ($ids !== []) {
                Db::name(JobQueue::LOG_TABLE)->whereIn('job_id', $ids)->delete();
            }
            Db::name(JobQueue::TABLE)->whereIn('queue', [$queueA, $queueB])->delete();
        };

        try {
            $idA = $push(['mark' => 'a'], ['queue' => $queueA]);

            // 白名单：只盯 B，而 B 里没有到期作业 —— A 的作业不能被顶上来
            same(null, JobQueue::reserve([$queueB]), '白名单队列没有到期作业时应返回 null，而不是越界认领别的队列');

            // 黑名单：排除 A 之后，认领到的绝不能是 A 的作业
            for ($i = 0; $i < 20; $i++) {
                $job = JobQueue::reserve([], [$queueA]);
                if ($job === null) {
                    break;
                }
                ok((string)$job['queue'] !== $queueA, '黑名单里的队列不应被认领');
                $release($job);
            }

            // 白名单命中：A 的消费者拿得到 A 的作业，且认领时登记了持有者
            $claimed = JobQueue::reserve([$queueA]);
            ok($claimed !== null && (int)$claimed['id'] === $idA, '白名单队列应能认领到自己的作业');
            contains('#', (string)$claimed['runner'], '认领时应登记持有者（主机名#PID）');
            $release($claimed);
        } finally {
            $cleanup();
        }
    }, true);

    test('回收只看持有者是否还活着：慢作业不重跑，死进程才回收', function () use ($queue, $cleanupJobs, $liveConsumer): void {
        $stale = date('Y-m-d H:i:s', time() - JobQueue::STALE_SECONDS - 60);

        $insert = static function (string $runner) use ($queue, $stale): int {
            return (int)Db::name(JobQueue::TABLE)->insertGetId([
                'queue'        => $queue,
                'target'       => JobQueueItestProbe::class,
                'payload'      => '{}',
                'status'       => JobQueue::STATUS_RUNNING,
                'attempts'     => 1,
                'max_attempts' => 3,
                'available_at' => $stale,
                'reserved_at'  => $stale,
                'runner'       => $runner,
            ]);
        };

        try {
            // 老数据（升级前没有 runner 列的值）、跨主机（无法验证）都交给时间判定
            $legacy = $insert('');
            $remote = $insert('some-other-host#1234');

            // 同主机 + 有 posix 才能真探活：这里用**当前测试进程**冒充「跑得很慢的消费者」
            $selfId = 0;
            if (function_exists('posix_kill')) {
                $selfId = $insert(JobQueue::runnerId());
            }

            JobQueue::recoverStale();

            foreach ([$legacy => '没有持有者信息的历史行', $remote => '跨主机无法探活'] as $id => $label) {
                $row = Db::name(JobQueue::TABLE)->where('id', $id)->find();

                if ($liveConsumer) {
                    // 常驻 worker 可能已把它回收并**立刻认领**：状态会重新变成执行中，
                    // 这时只校验核心不变量 —— 不能永久卡在「执行中 + 过期认领时间」
                    $stuck = (int)$row['status'] === JobQueue::STATUS_RUNNING
                        && (string)$row['reserved_at'] <= $stale;
                    ok(!$stuck, $label . '：不能永久卡在执行中');
                } else {
                    same(JobQueue::STATUS_PENDING, (int)$row['status'], $label . '：按时间回收（宁可重跑也不能永远卡住）');
                }
            }

            if ($selfId > 0) {
                $row = Db::name(JobQueue::TABLE)->where('id', $selfId)->find();
                same(JobQueue::STATUS_RUNNING, (int)$row['status'], '持有者还活着（只是慢）不能被回收，否则同一条作业会跑第二遍');
            }
        } finally {
            $cleanupJobs();
        }
    }, true);

    test('调度顺序：严格 FIFO，priority 不再参与（谁都不能插队）', function (): void {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/plugin/cccms/support/JobQueue.php');

        ok(
            !str_contains($source, "->order('priority'"),
            '认领不能再按 priority 排序：高优先级作业插到队头会把同步 / 提审饿死'
        );
        ok(
            str_contains($source, "->order('id', 'asc')"),
            '认领必须按入队顺序（id 升序）'
        );
    });

    test('清理用例数据', function () use ($cleanupJobs, $cleanupExports): void {
        $cleanupJobs();
        $cleanupExports();
        ok(true);
    }, true);
};
