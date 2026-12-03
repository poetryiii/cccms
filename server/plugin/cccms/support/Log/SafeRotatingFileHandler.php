<?php

declare(strict_types=1);

namespace plugin\cccms\support\Log;

use Monolog\Handler\RotatingFileHandler;
use Throwable;

/**
 * 按天轮转的日志处理器：**写盘失败只丢这一条日志，绝不向业务抛异常**。
 *
 * ## 为什么需要它
 *
 * Monolog 的 StreamHandler 在 `fopen(..., 'a')` 失败时抛 UnexpectedValueException
 * （`The stream or file ... could not be opened in append mode`）。而 `support\Log`
 * 是把异常直接往上抛的，于是「日志写不进去」会沿着调用栈把**本来已经成功的业务**变成 500：
 *
 *   - 授权回调：账号与 grant 已写完库，才轮到写日志 → 用户看到失败页，以为没授权成功；
 *   - 组织同步：某个组织缺 `/ebp/advertiser/list/` 权限本该记一条 warning 后继续，
 *     结果异常把整次同步掀翻，连其它正常组织的数据都拿不回来。
 *
 * 日志是旁路，丢了可以再查；业务被日志打死不可接受。所以这里把 `write()` 整体兜住。
 *
 * ## 代价
 *
 * 「日志目录不可写」不再有明显报错，需要运维侧自己盯：`ls -l runtime/logs`、
 * 看当日文件 mtime 是否在增长。授权 / 同步等关键链路上另有显式的 safeLog 兜底（见
 * AccountOAuthLogic::safeLog）。
 *
 * ## 参数类型
 *
 * 用 `mixed` 而不是 `array` / `LogRecord`：本仓库锁定 Monolog 2（`array $record`），
 * Monolog 3 改成了 `LogRecord`。放宽参数类型在 PHP 7.4+ 合法（参数逆变），
 * 这样将来升级依赖时不用再改这个类。
 */
final class SafeRotatingFileHandler extends RotatingFileHandler
{
    protected function write(mixed $record): void
    {
        try {
            parent::write($record);
        } catch (Throwable) {
            // 故意静默：见类注释。这里不能再抛，否则等于把日志故障转嫁成业务故障。
        }
    }
}
