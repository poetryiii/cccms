<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;
use plugin\cccms\support\LogChain;
use plugin\cccms\support\SysConfig;
use think\facade\Db;

/**
 * 清理历史操作日志（框架内置定时任务）。
 *
 * 清理天数与开关都来自后台配置：
 *   - `log.auto_clean` —— 关闭后本任务直接跳过（含「立即执行」）；
 *   - `log.keep_days`  —— 保留多少天，`<= 0` 或未配置时不清理。
 *
 * 允许在任务的「参数」里临时覆盖配置（便于手工跑一次更激进的清理）：
 *   {"keep_days": 7}
 *
 * 说明：只清理 `sys_log`（操作日志）。定时任务自身的执行日志 `sys_crontab_log`
 * 不在本任务范围内 —— 它的保留策略与操作日志不同，需要时另建任务清理。
 */
class LogCleanTask implements CrontabPlatformTask, CrontabTask
{
    public function run(array $params = []): string
    {
        if (!SysConfig::getBool('log.auto_clean', true)) {
            return '已跳过：后台配置「自动清理日志」处于关闭状态（log.auto_clean=0）';
        }

        // 手工执行时允许用参数临时覆盖配置
        $keepDays = (int)($params['keep_days'] ?? SysConfig::getInt('log.keep_days', 30));
        if ($keepDays <= 0) {
            return '已跳过：日志保留天数未配置（log.keep_days<=0）';
        }

        $before  = date('Y-m-d H:i:s', strtotime("-{$keepDays} days"));
        $deleted = Db::name('log')->where('create_time', '<', $before)->delete();

        // 审计链是只增结构：清理删的是链头部，必须把校验起点前移到幸存的第一行，
        // 否则下一次 `cccms:log-verify` 会把「合法清理」报成断点（链中间的删除仍会被报出）
        if ($deleted > 0) {
            LogChain::reanchor();
        }

        return "已清理 {$deleted} 条 {$keepDays} 天前的操作日志";
    }
}
