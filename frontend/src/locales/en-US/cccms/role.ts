/**
 * Role management page.
 *
 * The key set mirrors `zh-CN/role.ts` exactly (`npm run i18n:check` verifies this).
 */
export default {
  // Search / left tree / table
  pleaseInput: 'Please enter',
  treeTitle: 'Role hierarchy',
  allRoles: 'All roles',
  onlyView: 'Showing only: {name} and its descendants',
  name: 'Role name',
  code: 'Role code',
  parent: 'Parent role',
  topRole: 'Top-level role',
  dataScope: 'Data scope',
  status: 'Status',
  enabled: 'Enabled',
  disabled: 'Disabled',

  // Member drawer title; includes the role name to avoid confusion with dept members
  memberTitle: 'Members of "{name}"',
  confirmDelete: 'Delete this role?',

  // Create / edit form
  createRole: 'New role',
  editRole: 'Edit role',
  nameRequired: 'Please enter a role name',
  codePlaceholder: 'e.g. sale_manager',
  codeRequired: 'Please enter a role code',
  parentTip: 'Check only this role’s own nodes; parents are inherited',
  scopeAll: 'All data',
  scopeDeptAndBelow: 'This department and below',
  scopeDept: 'This department',
  scopeSelf: 'Only yourself',
  scopeCustom: 'Custom rules',
  scopeCustomShort: 'Custom',
  scopeTip: 'Baseline; row-level rules stack on top',
  permNodes: 'Permission nodes',
  collapseAll: 'Collapse all',
  expandAll: 'Expand all',
  selectAll: 'Select all',
  clear: 'Clear',
  readonly: 'Read-only',
  readonlyTip: 'All writes rejected; not allowed for a role you hold',
  scopeMap: 'Per-module scope',
  scopeMapAdd: 'Add module',
  scopeMapKeyPlaceholder: 'Table name or prefix, e.g. order_* / file',
  scopeMapTip: 'Usually empty; key is a table name or prefix*',
  // Default name for a copy (used by "Copy permissions from" in the create drawer)
  copyNameSuffix: '{name} copy',

  // Create role: copy from an existing one
  copyFrom: 'Copy permissions from',
  copyFromPlaceholder: 'None — start from scratch',
  copyFromTip: 'Checks that role’s own nodes and prefills name/code',
  discardConfirm: 'You have unsaved changes. Close anyway?',

  // Grant health check shown after saving (advisory only)
  healthTitle: 'Saved, a few things need a second look',

  // Resource grants
  resource: 'Resource grants',
  resourceTitle: 'Resource grants — {name}',
  resourceType: 'Resource type',
  resourceIds: 'Allowed resource IDs',
  resourceIdsPlaceholder: 'One per line; empty = no restriction',
  resourceSearchPlaceholder: 'Empty = no restriction',
  resourceTip: 'Only narrows visibility; nodes and scope still apply',
  resourceSelectTip: 'Empty = no restriction; selected = only these',
  resourceNoType: 'No resource type; register one in a plugin',
  resourceSaveSuccess: 'Resource grants saved',

  // Set grants by module (shortcut for the checkbox tree)
  tierTitle: 'Set by module',
  tierTip: 'One click fills the module; fine-tune in the tree',
  tierRead: 'View',
  tierWrite: 'Edit',
  tierManage: 'Full',
  tierClear: 'Clear',
  tierCustom: 'Custom',
  tierNone: 'Not granted',
  tierModule: 'Module',
  tierLevel: 'Level',
  tierFilter: 'Filter modules',
  tierFilterEmpty: 'No matching modules',
  tierTreeTitle: 'Fine-tune buttons',

  // Role permission comparison (read-only)
  compare: 'Compare',
  compareTitle: 'Compare role permissions',
  compareLeft: 'Baseline role',
  compareRight: 'Compared role',
  compareCommon: '{count} nodes in common',
  compareOnlyLeft: 'Only “{name}” has',
  compareOnlyRight: 'Only “{name}” has',
  compareSame: 'Same effective permissions',
  compareScope: 'Data scope',
  compareNoScopeDiff: 'Data scope is the same',
  compareNoValue: 'No override',
  compareNone: 'No difference',
  compareEmpty: 'Pick two different roles to compare',

  // Grant change log (append-only)
  grantLog: 'Grant log',
  grantLogTitle: 'Grant change log — {name}',
  grantLogTip: 'Append-only: every change is recorded',
  grantLogAction: 'Action',
  grantLogEmpty: 'No grant changes yet',
  grantLogOperator: 'Operator',
  grantLogSelf: 'Role itself',
  grantLogCopyFrom: 'Copied from “{name}”',
  grantLogActionCreate: 'Role created',
  grantLogActionDelete: 'Role deleted',
  grantLogActionGrant: 'Granted',
  grantLogActionRevoke: 'Revoked',
  grantLogActionChange: 'Scope changed',
  grantLogNoValue: 'Not set',

  // Messages
  entityLabel: 'Role',
  saveSuccess: 'Saved successfully',
  deleteSuccess: 'Deleted successfully',
}
