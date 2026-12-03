<?php

declare(strict_types=1);

use plugin\cccms\support\CrontabRunner;
use plugin\cccms\support\CrontabTask;
use think\facade\Db;

/** 无副作用调度任务：回收用例里验证锁释放后能正常执行 */
final class CrontabItestEchoTask implements CrontabTask
{
    public function run(array $params = []): string
    {
        return 'echo-ok';
    }
}

/**
 * 定时任务运行锁（overlap=skip）的卡死回收。
 *
 * 重点回归「一直卡到：上次执行尚未结束，本次跳过」的两个永久卡死分支：
 * 1. 锁残留：调度进程被强杀（Windows 下 monitor 改文件即 taskkill /F /T），
 *    finally 没跑到，`running=1` 留在库里 —— `timeout=0` 时靠兜底阈值自愈；
 * 2. 无凭证锁：`running=1` 但 `running_at` 为空，release 按凭证比对谁也放不掉，
 *    必须直接回收。
 * 顺带覆盖：skip 提示要带锁持有时长（残留锁显示几小时，真在跑是几十秒，一眼可分）。
 *
 * 需要真实 MySQL（`sys_crontab` / `sys_crontab_log`）。
 */
return static function (): void {
    suite('定时任务运行锁：卡死回收与跳过提示');

    $marker = '__itest_lock__';

    $cleanup = static function () use ($marker): void {
        $ids = Db::name('crontab')->where('name', $marker)->column('id');
        if ($ids !== []) {
            Db::name('crontab_log')->whereIn('crontab_id', $ids)->delete();
            Db::name('crontab')->whereIn('id', $ids)->delete();
        }
    };

    /** 建一条立即执行回显的任务，并可按需预置残留锁 */
    $makeTask = static function (array $overrides = []) use ($marker): array {
        $row = array_merge([
            'name'       => $marker,
            'group_name' => '',
            'expression' => '0 0 2 * * *',
            'target'     => CrontabItestEchoTask::class,
            'params'     => '{}',
            'status'     => 1,
            'overlap'    => 'skip',
            'timeout'    => 0,
            'remark'     => '',
        ], $overrides);

        $id = (int)Db::name('crontab')->insertGetId($row);

        return Db::name('crontab')->where('id', $id)->find();
    };

    /** 预置一条残留锁：running=1 + running_at 指定时刻 */
    $holdLock = static function (int $taskId, int $startedAt, ?string $runningAt = null): void {
        Db::name('crontab')->where('id', $taskId)->update([
            'running'    => 1,
            'running_at' => $runningAt ?? date('Y-m-d H:i:s', $startedAt),
        ]);
    };

    test('锁残留 + timeout=0：超过兜底阈值应回收并正常执行（而不是永久 skip）', function () use ($makeTask, $holdLock, $cleanup): void {
        try {
            $task = $makeTask();
            $id   = (int)$task['id'];
            // 两小时前开始的锁：早于 1 小时兜底阈值，但任务没配 timeout
            $holdLock($id, time() - 2 * 3600);

            $result = CrontabRunner::execute($task, time(), 'cron');
            same(1, (int)$result['status'], '残留锁应被兜底回收并正常执行任务');
            same('echo-ok', $result['output'], '任务应真的跑起来');

            $row = Db::name('crontab')->where('id', $id)->find();
            same(0, (int)$row['running'], '执行结束锁应释放');

            $release = Db::name('crontab_log')->where('crontab_id', $id)->where('status', 3)->find();
            ok($release !== null, '回收时应写 status=3 留痕日志');
            contains('兜底阈值', (string)($release['output'] ?? ''), '留痕要说明是 timeout=0 的兜底回收，运维能看出任务没配 timeout');
        } finally {
            $cleanup();
        }
    }, true);

    test('锁残留 + timeout>0：仍按配置的超时回收', function () use ($makeTask, $holdLock, $cleanup): void {
        try {
            $task = $makeTask(['timeout' => 60]);
            $id   = (int)$task['id'];
            $holdLock($id, time() - 600);

            $result = CrontabRunner::execute($task, time(), 'cron');
            same(1, (int)$result['status'], '超过配置的 timeout 应回收并执行');

            $release = Db::name('crontab_log')->where('crontab_id', $id)->where('status', 3)->find();
            ok($release !== null, '应写 status=3 留痕日志');
            contains('任务配置的超时', (string)($release['output'] ?? ''), '按配置超时回收时要与兜底回收区分开');
        } finally {
            $cleanup();
        }
    }, true);

    test('无凭证锁（running=1 且 running_at 为空）应立即回收', function () use ($makeTask, $holdLock, $cleanup): void {
        try {
            $task = $makeTask();
            $id   = (int)$task['id'];
            // release 按 running_at 凭证比对，NULL 锁谁都放不掉：必须当残留直接回收
            Db::name('crontab')->where('id', $id)->update(['running' => 1, 'running_at' => null]);

            $result = CrontabRunner::execute($task, time(), 'cron');
            same(1, (int)$result['status'], '无凭证锁应立即回收并正常执行');
        } finally {
            $cleanup();
        }
    }, true);

    test('锁持有不久（timeout=0 未超兜底）：正常跳过，提示带持有时长', function () use ($makeTask, $holdLock, $cleanup): void {
        try {
            $task = $makeTask();
            $id   = (int)$task['id'];
            $holdLock($id, time() - 120);

            $result = CrontabRunner::execute($task, time(), 'cron');
            same(2, (int)$result['status'], '未超兜底阈值应跳过本次');
            contains('已持有 2 分钟', (string)$result['output'], '跳过提示要带锁持有时长，残留锁与慢任务一眼可分');

            $row = Db::name('crontab')->where('id', $id)->find();
            same(1, (int)$row['running'], '跳过不能动别人的锁');

            $log = Db::name('crontab_log')->where('crontab_id', $id)->where('status', 2)->find();
            ok($log !== null, '跳过应写 status=2 日志');
        } finally {
            $cleanup();
        }
    }, true);

    test('正常执行：抢锁 → 执行 → 释放（回归既有语义）', function () use ($makeTask, $cleanup): void {
        try {
            $task = $makeTask();
            $id   = (int)$task['id'];

            $result = CrontabRunner::execute($task, time(), 'cron');
            same(1, (int)$result['status']);
            same('echo-ok', $result['output']);

            $row = Db::name('crontab')->where('id', $id)->find();
            same(0, (int)$row['running'], '执行结束应释放锁');
            ok($row['running_at'] === null, '释放时应清掉持有凭证');
        } finally {
            $cleanup();
        }
    }, true);

    test('清理用例数据', function () use ($cleanup): void {
        $cleanup();
        ok(true);
    }, true);
};
