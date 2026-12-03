<?php

declare(strict_types=1);

/** 定时任务相关文案。 */
return [
    'expression_invalid'     => 'cron 非法或一年内不触发（六段）',
    'target_invalid'         => '目标非法：需实现 CrontabTask 的类',
    'target_platform_only'   => '高危任务仅超管可创建',
    'overlap_invalid'        => '重叠策略只能 skip 或 allow',
    'long_running_invalid'   => '长任务只能 0（同步）或 1（队列）',
    'timeout_invalid'        => '超时秒数不能为负数（0 表示不限）',
    'retry_times_invalid'    => '失败重试次数需在 0~10 之间',
    'retry_interval_invalid' => '重试间隔至少 1 秒',
    'group_name_too_long'    => '任务分组不能超过 32 个字符',
    'params_invalid'         => '参数必须是合法的 JSON 对象',
    'not_found'              => '定时任务不存在',
    'no_permission'          => '无权操作该定时任务',
];
