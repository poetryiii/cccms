<?php

declare(strict_types=1);

/** Role module messages. */
return [
    'not_found'              => 'Role not found',
    'no_permission'          => 'You are not allowed to operate this role',
    'super_member_locked'    => 'Members of the super administrator role cannot be removed; change the user role instead',
    'code_required'          => 'Role code cannot be empty',
    // Same as user.username_exists: never confirm existence
    'code_exists'            => 'That role code is unavailable, please choose another',
    'code_in_trash'          => 'That role code is unavailable; if it was deleted by this tenant, restore or permanently delete it from the recycle bin first',
    'code_generate_failed'   => 'Unable to generate a role code automatically, please specify one manually',
    'parent_not_found'       => 'Parent role not found',
    'inherit_depth_exceeded' => 'Role inheritance depth cannot exceed 5 levels',
    'cannot_delete_super'    => 'The super administrator role cannot be deleted',
    'has_children'           => 'This role has child roles and cannot be deleted',
    'copy_suffix'            => ' Copy',
    'super_only'             => 'Only a super administrator can modify the super administrator role',
    'scope_invalid'          => 'Data scope must be one of 1~5',
    'scope_map_invalid'      => 'Invalid per-module scope map: keys must be table names or "prefix*", values 1~5',
    // Grant ceiling (GrantGuard): never reveal what the operator actually holds
    'grant_nodes_exceeded'   => 'Cannot grant permission nodes you do not hold: {nodes}',
    'grant_scope_exceeded'   => 'Cannot grant a data scope wider than your own',
    'grant_role_exceeded'    => 'Cannot assign a role with more permissions than your own: {nodes}',
    'grant_super_forbidden'  => 'Cannot assign the super administrator role',
    'resource_forbidden'     => 'No access to this {label}',
    'resource_type_invalid'  => 'Unknown resource grant type: {type}',
    'role_not_found'         => 'Role not found or deleted',
    'readonly_super_forbidden' => 'The super administrator role cannot be marked read-only',
    'readonly_self_lockout'  => 'You cannot mark a role you hold (including inherited ones) as read-only: you would lock yourself out of all writes',
    // Grant health check (advisory only, never blocks saving)
    'health_missing_menu'    => '“{node}” is granted without its menu “{menu}”: the page will not be reachable, yet the API still works',
    'health_no_action'       => '“{menu}” is reachable but none of its buttons are granted: it opens as a read-only page with no actions',
    // Role permission comparison (read-only)
    'compare_invalid'        => 'Pick two different roles',
    // Grant change log (target snapshots written by RoleGrantRecorder)
    'grant_target_scope'     => 'Data scope',
    'grant_target_scope_map' => 'Per-module data scope',
    // Grant change log actions
    'grant_action_create'    => 'Role created',
    'grant_action_delete'    => 'Role deleted',
    'grant_action_grant'     => 'Granted',
    'grant_action_revoke'    => 'Revoked',
    'grant_action_change'    => 'Scope changed',
];
