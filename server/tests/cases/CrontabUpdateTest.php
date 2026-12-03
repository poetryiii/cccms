<?php

declare(strict_types=1);

use plugin\cccms\app\logic\CrontabLogic;
use plugin\cccms\support\ApiException;
use plugin\cccms\support\CrontabTask;
use plugin\cccms\support\ErrorCode;
use think\facade\Db;

/** 无副作用调度目标：只用于满足 `assertValid()` 的 target 判定 */
final class CrontabUpdateItestTask implements CrontabTask
{
    public function run(array $params = []): string
    {
        return 'ok';
    }
}

/**
 * 定时任务的部分更新（`CrontabLogic::update()`）。
 *
 * 回归点：状态开关只提交 `status`，服务端是「原值合并后校验」——
 * 陈旧数据里 `retry_times=0` / `retry_interval=0` 的行（历史 seed 就是这么写的）
 * 会因为「重试间隔至少 1 秒」被挡住，表现为点开关就报错。间隔在有重试时仍然必须 ≥ 1。
 *
 * 需要真实 MySQL（`sys_crontab`）。
 */
return static function (): void {
    suite('定时任务部分更新');

    $marker = '__itest_crontab_update__';

    $cleanup = static function () use ($marker): void {
        Db::name('crontab')->where('name', $marker)->delete();
    };

    /** @param array<string,mixed> $overrides */
    $makeTask = static function (array $overrides = []) use ($marker): int {
        return (int)Db::name('crontab')->insertGetId(array_merge([
            'name'           => $marker,
            'group_name'     => '',
            'expression'     => '0 0 2 * * *',
            'target'         => CrontabUpdateItestTask::class,
            'params'         => '{}',
            'status'         => 1,
            'overlap'        => 'skip',
            'timeout'        => 0,
            'retry_times'    => 0,
            'retry_interval' => 0,
            'remark'         => '',
        ], $overrides));
    };

    test('只改状态：陈旧数据的 retry_interval=0 不该挡住开关', function () use ($makeTask, $cleanup): void {
        try {
            $id = $makeTask();

            CrontabLogic::update($id, ['status' => 0]);

            same(0, (int)Db::name('crontab')->where('id', $id)->value('status'), '状态应已落库');
            // 只改状态：其它列不能被顺手改写（尤其是那个 0 秒间隔）
            same(0, (int)Db::name('crontab')->where('id', $id)->value('retry_interval'), '未提交的字段应保持原值');
        } finally {
            $cleanup();
        }
    }, true);

    test('不重试时间隔可以为 0（没有语义），有重试时仍要求 ≥ 1 秒', function () use ($makeTask, $cleanup): void {
        try {
            $id = $makeTask();

            // retry_times=0：间隔不参与任何逻辑，允许原样保存
            CrontabLogic::update($id, ['retry_times' => 0, 'retry_interval' => 0]);
            same(0, (int)Db::name('crontab')->where('id', $id)->value('retry_interval'));

            // 开了重试就必须给间隔，否则重试会在 0 秒后立刻连环触发
            $threw = false;
            try {
                CrontabLogic::update($id, ['retry_times' => 3, 'retry_interval' => 0]);
            } catch (ApiException $e) {
                $threw = true;
                same(ErrorCode::PARAM_INVALID, (int)$e->getCode(), '应是参数错误');
                contains('重试间隔', $e->getMessage(), '文案应说明是重试间隔');
            }
            ok($threw, 'retry_times>0 且间隔为 0 应被拒绝');
        } finally {
            $cleanup();
        }
    }, true);
};
