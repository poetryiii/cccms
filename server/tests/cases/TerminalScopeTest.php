<?php

declare(strict_types=1);

use plugin\cccms\app\job\TerminalJob;
use plugin\cccms\app\logic\TerminalLogic;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\ErrorCode;
use plugin\cccms\support\JobQueue;
use plugin\cccms\support\UserContext;
use think\facade\Db;

/**
 * 终端执行记录的操作者收敛。
 *
 * 背景：`sys_job` 是平台级表，没有 `user_id` 列（发起人写在 `payload.user_id`），
 * 所以终端历史一开始是「全平台可见」。只要把 `terminal:history` 节点授权给某个租户角色，
 * 该租户管理员就能看到别家跑过的命令与输出（备份/归档命令的输出里带库名、表名、路径）。
 *
 * 现在的口径：
 *   - 超管：看全部（终端本来就是平台运维功能）；
 *   - 非超管：只能看**自己投递**的作业，`logs()` 越权与不存在同样返回 404
 *     （不区分两者，避免拿 job_id 探测别租户跑没跑过）。
 */
return static function (): void {
    suite('终端执行记录：按操作者收敛（防跨租户读取）');

    // 用固定前缀标记，便于清理，避免污染真实的终端历史
    $marker  = 'terminal-scope-probe-' . bin2hex(random_bytes(4));
    $ownerId = 9876501;
    $otherId = 9876502;

    $cleanup = static function () use ($marker): void {
        Db::name(JobQueue::TABLE)
            ->whereRaw('payload LIKE ?', ['%' . $marker . '%'])
            ->delete();
    };

    /**
     * 直接插一行「已死信」的终端作业。
     *
     * 刻意不走 `JobQueue::push()`：本机会有常驻 worker 在消费队列，
     * push 出来的待执行行可能被真实进程认领并尝试执行（payload 里的 probe 命令并不存在）。
     * status = 4（死信）不会被任何消费者认领，而 history() / logs() 不按状态过滤，
     * 正好用来测「可见性」这一件事。
     */
    $push = static function (int $userId) use ($marker): int {
        return (int)Db::name(JobQueue::TABLE)->insertGetId([
            'queue'        => TerminalLogic::QUEUE,
            'target'       => TerminalJob::class,
            'payload'      => (string)json_encode([
                'key'     => 'probe',
                'params'  => ['probe' => $marker],
                'user_id' => $userId,
            ]),
            'status'       => 4,
            'attempts'     => 1,
            'max_attempts' => 1,
            'available_at' => date('Y-m-d H:i:s'),
            'finished_at'  => date('Y-m-d H:i:s'),
        ]);
    };

    test('非超管只看到自己投递的终端作业', function () use ($cleanup, $push, $ownerId, $otherId): void {
        // requireTable 走的是原生 SQL（不加表前缀），这里必须用物理表名
        requireTable('sys_job');
        $cleanup();

        try {
            $mine   = $push($ownerId);
            $theirs = $push($otherId);

            $ids = array_map(
                static fn (array $row): int => (int)$row['id'],
                TerminalLogic::history(new UserContext(id: $ownerId, username: 'tenant-a'))
            );

            ok(in_array($mine, $ids, true), '自己投递的作业必须在历史里');
            ok(!in_array($theirs, $ids, true), '别家投递的作业不能出现在历史里');
        } finally {
            $cleanup();
        }
    }, true);

    test('读取他人作业输出：与不存在一样返回 404（不泄漏存在性）', function () use ($cleanup, $push, $ownerId, $otherId): void {
        requireTable('sys_job');
        $cleanup();

        try {
            $mine   = $push($ownerId);
            $theirs = $push($otherId);
            $me     = new UserContext(id: $ownerId, username: 'tenant-a');

            // 自己的能读
            same($mine, (int)TerminalLogic::logs($mine, $me)['job']['id']);

            // 别人的读不到，且错误码与「不存在」一致
            try {
                TerminalLogic::logs($theirs, $me);
                fail('读取他人作业输出应 404，但没有抛异常');
            } catch (ApiException $e) {
                same(ErrorCode::NOT_FOUND, $e->getCode());
            }

            try {
                TerminalLogic::logs(999999999, $me);
                fail('不存在的作业应 404，但没有抛异常');
            } catch (ApiException $e) {
                same(ErrorCode::NOT_FOUND, $e->getCode());
            }
        } finally {
            $cleanup();
        }
    }, true);

    test('超管可查看全部终端作业', function () use ($cleanup, $push, $ownerId, $otherId): void {
        requireTable('sys_job');
        $cleanup();

        try {
            $mine   = $push($ownerId);
            $theirs = $push($otherId);

            $super = new UserContext(id: 1, username: 'admin', superAdmin: true);
            $ids   = array_map(
                static fn (array $row): int => (int)$row['id'],
                TerminalLogic::history($super)
            );

            ok(in_array($mine, $ids, true), '超管应看到全部作业');
            ok(in_array($theirs, $ids, true), '超管应看到全部作业');
        } finally {
            $cleanup();
        }
    }, true);
};
