<?php

declare(strict_types=1);

namespace plugin\cccms\command\task;

use plugin\cccms\app\logic\OnlineLogic;
use plugin\cccms\support\CrontabPlatformTask;
use plugin\cccms\support\CrontabTask;

/**
 * 回收在线会话索引里的过期成员（框架内置定时任务，默认每 5 分钟）。
 *
 * 索引是 ZSet（member = jti），会话明细是带 TTL 的 Hash：明细到期后索引成员**不会**
 * 自己消失。不定期清理会让「在线人数」虚高、`/online` 列表分页出现整页空的僵尸记录。
 * 列表查询只会顺手摘掉当前页命中的成员，「没人打开列表」时就只能靠这里兜底。
 *
 * 清理逻辑见 `OnlineSession::prune()`：先按分数整段删掉必然过期的，再对剩余成员做有上界的探活。
 */
class OnlineIndexCleanTask implements CrontabPlatformTask, CrontabTask
{
    public function run(array $params = []): string
    {
        return sprintf('已清理 %d 个过期的在线会话索引成员', OnlineLogic::prune());
    }
}
