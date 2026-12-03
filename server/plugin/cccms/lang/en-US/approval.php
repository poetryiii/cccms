<?php

declare(strict_types=1);

/** High-risk operation approvals (backend messages). */
return [
    'submitted'  => 'Submitted for approval, waiting for another operator',
    'approved'   => 'Approved and executed',
    'rejected'   => 'Rejected',
    'revoked'    => 'Withdrawn',

    'not_found'  => 'Approval not found or outside your visibility',
    'not_pending' => 'This approval has already been handled',
    'already_handled' => 'This approval was just handled by someone else, please refresh',
    'self_approve_denied' => 'You cannot approve your own request',
    'revoke_denied' => 'Only the requester can withdraw the request',
    'comment_required' => 'A reason is required when rejecting',
    'applicant_missing' => 'The requester is no longer active, the approval cannot be executed',
    'exec_failed' => 'Execution failed: {reason}',
    'exec_internal_error' => 'Internal error, please contact the administrator with trace_id={trace}',
    'action_unknown' => 'Unknown high-risk action: {action}',

    'status_pending'   => 'Pending',
    'status_approving' => 'Executing',
    'status_rejected'  => 'Rejected',
    'status_revoked'   => 'Withdrawn',
    'status_executed'  => 'Executed',
    'status_failed'    => 'Failed',
];
