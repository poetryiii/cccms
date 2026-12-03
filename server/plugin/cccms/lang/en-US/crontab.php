<?php

declare(strict_types=1);

/** Scheduled task messages. */
return [
    'expression_invalid'     => 'Invalid cron expression, or it will not trigger within the next year (six fields: second minute hour day month weekday, e.g. 0 0 */5 * * *)',
    'target_invalid'         => 'Invalid execution target: it must be a class implementing CrontabTask in code',
    'target_platform_only'   => 'This task is a high-risk operation (full backup, site-wide log cleanup) and can only be created by a super admin',
    'overlap_invalid'        => 'Overlap policy must be skip or allow',
    'long_running_invalid'   => 'Long-running flag must be 0 (run synchronously) or 1 (dispatch to the job queue)',
    'timeout_invalid'        => 'Timeout seconds cannot be negative (0 means unlimited)',
    'retry_times_invalid'    => 'Retry times must be between 0 and 10',
    'retry_interval_invalid' => 'Retry interval must be at least 1 second',
    'group_name_too_long'    => 'Task group name cannot exceed 32 characters',
    'params_invalid'         => 'Params must be a valid JSON object',
    'not_found'              => 'Scheduled task not found',
    'no_permission'          => 'No permission to operate this scheduled task',
];
