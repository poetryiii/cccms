<?php

declare(strict_types=1);

/** System configuration messages. */
return [
    'admin_only' => 'The {group} group affects system security (login protection / upload allowlist / password reset channels) and can only be modified by the platform super admin',
    'admin_only_item' => '{name} affects platform credentials or site security and can only be modified by the platform super admin',

    'reason_save' => 'Save settings',
    'reason_rollback' => 'Rollback to previous version',

    'no_prev_version' => 'No previous version to roll back to (only one version is kept; available after the first change)',
    'item_not_found' => 'Setting {name} does not exist or is disabled',
];
