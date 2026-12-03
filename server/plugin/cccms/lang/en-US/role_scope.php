<?php

declare(strict_types=1);

/** Scope grants (user × role × dept, optional validity period). */
return [
    'period_invalid' => 'Invalid period: the end must be later than the start',
    'period_expired' => 'The end time is already in the past; such a grant would have no effect',
    'time_invalid' => 'Unsupported time format: {value} (use Y-m-d or Y-m-d H:i:s)',
    'target_missing' => 'Target does not exist or does not belong to this tenant: {table}#{id}',
    'role_not_held' => 'The user does not hold this role yet: scope grants only take effect for held roles, assign the role first',
    'not_found' => 'Grant record not found',
    'revoked_manual' => 'Revoked manually',
    'granted' => 'Granted',
    'revoked' => 'Revoked',
];
