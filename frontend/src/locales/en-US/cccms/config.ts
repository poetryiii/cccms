/**
 * System configuration page.
 *
 * The key set mirrors `zh-CN/config.ts` exactly.
 * Item titles (`title`), remarks (`remark`), group names (`group_label`) and values are localized by the
 * backend per request and are not kept here.
 */
export default {
  pageTitle: 'System configuration',
  totalCount: '{count} item(s)',
  pluginSystem: 'System',
  /** Plugin item has no value in sys_config: the db/config.php declared default takes effect */
  notConfigured: 'Not set',
  /** Modifiable by the platform super admin only (backend rejects the whole batch otherwise) */
  adminOnly: 'Super admin only',
  /** Plugin display names: key is sys_config.plugin (plugin directory name), falls back to the raw name */
  plugin: {
    cccms: 'Framework',
  },
  dirtyCount: '{count} unsaved',
  searchPlaceholder: 'Search items / keys',
  discard: 'Discard changes',
  saveCount: 'Save ({count})',
  all: 'All',
  ungrouped: 'Ungrouped',
  noMatch: 'No matching items',
  empty: 'No items',
  selectPlaceholder: 'Please select',
  inputPlaceholder: 'Please enter',
  wmVarHint: 'Variables (click to insert):',
  passwordPlaceholder: 'Blank = unchanged (stored encrypted)',
  discarded: 'Unsaved changes discarded',
  savedCount: 'Saved {count} item(s)',
  copied: 'Copied: {name}',
  copyFailed: 'Copy failed, please select manually',
  leaveTitle: 'Unsaved changes',
  leaveConfirm: 'Unsaved changes; leave anyway?',
  leaveConfirmButton: 'Leave',
  stayButton: 'Stay on this page',

  rollback: 'Roll back',
  rollbackConfirm: 'Roll back? {name} is overwritten with the previous value',
  rollbackAvailable: 'Rollback available',
  rolledBack: 'Rolled back to the previous version',
  rollbackFailed: 'Rollback failed',
}
