<?php

declare(strict_types=1);

/** Export task center messages. */
return [
    'task_not_found' => 'Export task not found',
    'task_not_ready' => 'Export is not ready yet, please try again later',
    'task_expired'   => 'The export file has expired, please export again',
    'retry_only_failed' => 'Only failed export tasks can be retried',
    'unknown_type'   => 'Unknown export type',
    'applicant_missing' => 'The requester has been deleted or disabled; the export was aborted instead of falling back to platform-wide data',
    'no_disk_space'  => 'Not enough disk space ({mb}MB free required). Clean up old exports and try again',
];
