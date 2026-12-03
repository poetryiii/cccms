<?php

declare(strict_types=1);

/**
 * Common messages (backend).
 *
 * Key convention: `{namespace}.{key}`, where the namespace maps to a file in this directory.
 * Missing keys fall back to zh-CN; if both locales lack the key, the key itself is returned
 * and a warning is logged.
 */
return [
    'not_logged_in'          => 'Not signed in',
    'revoke_unavailable'     => 'The session service is unavailable, so the operation did not take effect. Please try again later',
    'platform_only'          => 'This is a platform-level operation ({node}) and is only available in the platform tenant',
    'idempotency_key_reuse'  => 'The same idempotency key was reused with a different request body; generate a new key per operation',
    'session_expired'        => 'Your session has expired, please sign in again',
    'csrf_invalid'           => 'This page has expired, please refresh and try again',
    'tenant_context_missing' => 'Tenant context is missing, the operation was rejected',
    'invalid_credentials'    => 'Invalid credentials or the user no longer exists',
    'unauthorized'           => 'Not signed in or the session has expired',
    'no_permission'          => 'Permission denied: {slug}',
    'permission_not_declared' => 'Endpoint does not declare a permission: {target}',
    'readonly_forbidden'      => 'This role is read-only; write operations are not allowed',
    'too_many_requests'      => 'Too many requests, please retry in {seconds} seconds',

    // ---- protocol-level errors (emitted by middleware, not tied to a business module) ----
    'method_not_allowed'     => 'Request method not allowed: {method}',
    'encoding_not_acceptable' => 'Response encoding not acceptable: {encoding}',

    // ---- generic operation results (controller response message, reused across modules) ----
    'created'          => 'Created successfully',
    'updated'          => 'Updated successfully',
    'deleted'          => 'Deleted successfully',
    'update_no_effect' => 'The record no longer exists or is outside your data scope. Please refresh and retry.',
    'request_processing' => 'The same request is still being processed. Please do not submit again.',
    'idempotency_key_invalid' => 'Invalid Idempotency-Key (8-64 chars: letters, digits, dot, underscore or dash).',
    'saved'            => 'Saved successfully',
    'imported'         => 'Imported successfully',
    'copied'           => 'Copied successfully',
    'generated'        => 'Generated successfully',
    'moved'            => 'Moved successfully',
    'reset'            => 'Reset successfully',
    'logged_out'       => 'Signed out',
    'exec_success'     => 'Execution succeeded',
    'exec_failed'      => 'Execution failed',
    'marked_read'      => 'Marked as read',
    'marked_all_read'  => 'All marked as read',
    'forced_offline'   => 'Forced offline',
    'password_changed' => 'Password updated',
    'device_offline'   => 'That device has been signed out',

    // bulk results with count
    'updated_count'    => 'Updated {count} item(s)',
    'deleted_count'    => 'Deleted {count} item(s)',
    'assigned_count'   => 'Assigned {count} item(s)',
    'member_added'     => 'Added {count} member(s)',
    'member_removed'   => 'Removed {count} member(s)',
    'restored_count'   => 'Restored {count} item(s)',
    'purged_count'     => 'Permanently deleted {count} item(s)',

    // generic validation
    'select_required'  => 'Please select data to operate on',
    'deep_page'        => 'Pagination limit exceeded ({max} rows); narrow the time range or use "load more"',
    'batch_limit'      => 'Up to {max} items per request, please split the operation',
    'param_invalid'    => 'Invalid value for "{field}"',
    'path_id_invalid'  => 'Resource identifier must be a positive integer',
];
