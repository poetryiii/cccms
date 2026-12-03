<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;
use plugin\cccms\support\RoleScope;

/**
 * 作用域授权到期回收（序号 32，框架内置定时任务）。
 *
 * 每 10 分钟跑一次：把 `valid_to` 已过、还没收回的授权标成已收回。
 * 为什么不按精确到期时间去排程：授权是「分钟级」的运维对象，
 * 10 分钟延迟换一条固定的 cron，比给每条授权建一次性任务简单得多
 * （后者还要处理「授权被延长后把旧任务撤掉」这种同步问题）。
 *
 * 只标 `revoked_at`，不删行 —— 授权历史要能回答「他曾经管过哪些部门」。
 */
class RoleScopeExpireTask implements CrontabPlatformTask, CrontabTask
{
    public function run(array $params = []): string
    {
        $count = RoleScope::expire();

        return $count > 0 ? "已回收 {$count} 条到期的作用域授权" : '没有到期的授权';
    }
}
