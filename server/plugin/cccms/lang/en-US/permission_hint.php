<?php

declare(strict_types=1);

/**
 * Hints for dangerous permission nodes (shown on hover in the grant tree).
 *
 * **A key exists only when a hint is needed**: this file is the "worth warning about"
 * list. Unlisted nodes show no icon — wording is never guessed from the action name
 * ("export / read" mean different things per module, and a wrong hint is worse than none).
 *
 * Each line answers "what happens if this is granted", not "how to use it":
 * steps change with the UI, consequences do not.
 */
return [
    // Roles are the source of permissions: editing a role is close to editing anyone's access
    'cccms:role:save'           => 'Creates a role and grants nodes/scopes directly: any permission set can be assembled',
    'cccms:role:update'         => 'Edits an existing role: can raise or lower anyone who holds it',
    'cccms:role:delete'         => 'Every member loses this role immediately (soft delete, restorable)',
    'cccms:role:resource_save'  => 'Changes which accounts / links / companies this role may use; empty = no narrowing',
    'cccms:role:member_add'     => 'Adding a user hands them this whole permission set, possibly wider than their own',
    'cccms:role:member_remove'  => 'Removing a user takes this permission set away on their next request',
    'cccms:role:grant_log'      => 'Can read every role grant change, including other administrators\' edits',

    // Accounts
    'cccms:user:reset_password' => 'Can change this account password and then sign in as that user',
    'cccms:user:batch_assign'   => 'Replaces the user role set as a whole: unchecked roles are removed',
    'cccms:user:delete'         => 'Deletes the account (soft delete, restorable from the recycle bin)',
    'cccms:user:force_delete'   => 'Permanently deletes the account, not restorable',
    'cccms:user:read'           => 'User detail contains phone, email and other personal data',
    'cccms:user:permissions'    => 'Reveals which permissions a person holds: a sensitive surface',
    'cccms:user:revoke_roles'   => 'Clears every direct role of this user: their admin access stops immediately (departments / posts stay)',

    // Menus are permission nodes
    'cccms:menu:save'           => 'Adds a permission node: the grant tree and API checks both key off this slug',
    'cccms:menu:update'         => 'Changing a slug invalidates every button already granted under the old slug',
    'cccms:menu:delete'         => 'Deleting a node also revokes it from every role that held it',

    // Data scope
    'cccms:data_rule:save'      => 'Row-level rules stack on top of the data scope and can widen "self / department only"',
    'cccms:data_rule:table_save'=> 'Decides which tables accept row-level rules; registered tables can have their scope rewritten',

    // Platform plumbing
    'cccms:config:save'         => 'Edits system settings that can affect the whole site, including security switches',
    'cccms:terminal:run'        => 'Runs commands on the server: both application and host access in one node',
    'cccms:upgrade:run'         => 'Triggers an upgrade that changes database structure and code',
    'cccms:backup:download'     => 'Downloads a full database backup, including every tenant',
    'cccms:backup:restore'      => 'Overwrites the current database with a backup: a production rollback',
    'cccms:log:delete'          => 'Deletes audit logs and leaves gaps in the trail',
    'cccms:log:export'          => 'Exports logs including IP, user agent and request payloads',
    'cccms:crontab:run'         => 'Runs the job now, as the tenant that owns it',
    'cccms:job:replay'          => 'Re-queues every selected job: replaying a dead letter repeats its side effects (notifications / charges / writes)',

];
