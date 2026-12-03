/**
 * English language pack — generic buttons and global messages.
 *
 * The key set mirrors `zh-CN/common.ts` exactly (`npm run i18n:check` verifies this).
 */
export default {
  confirm: 'Confirm',
  cancel: 'Cancel',
  save: 'Save',
  delete: 'Delete',
  create: 'Create',
  edit: 'Edit',
  search: 'Search',
  reset: 'Reset',
  export: 'Export',
  refresh: 'Refresh',
  back: 'Back',
  tip: 'Tip',
  copy: 'Copy',
  copied: 'Copied',
  // Boolean display (the "yes / no" column in detail tables)
  yes: 'Yes',
  no: 'No',
  success: 'Operation succeeded',
  required: 'Required',
  saved: 'Saved',
  deleted: 'Deleted',
  close: 'Close',
  copyFailed: 'Copy failed',
  requestFailed: 'Request failed',
  requestError: 'Request error ({status})',
  // Fallbacks when the backend sends no message — more actionable than "Request error (429)"
  rateLimited: 'Too many requests, please try again later',
  forbiddenRequest: 'No permission for this action; contact an admin',
  serverBusy: 'Service unavailable, please retry later',
  networkError: 'Network error; check the service is running',
  loginExpired: 'Session expired, please sign in again',
  // Appended to error messages so users can search the action in the log page
  actionIdSuffix: ' (action {id})',
  // Built-in copy for the node picker (ArtNodePicker); callers need not be aware of it
  nodePicker: {
    clear: 'Clear',
    expandAll: 'Expand all',
    collapseAll: 'Collapse all',
    selectAll: 'Select all',
    searchPlaceholder: 'Enter keywords to search',
    searching: 'Searching…',
    noMatchUser: 'No matching user',
  },
  // Icon picker (ArtIconPicker)
  iconPicker: {
    placeholder: 'Select an icon',
    search: 'Search icon name',
    empty: 'No matching icons',
    clear: 'Clear icon',
    loading: 'Loading the RemixIcon library…',
    styleAll: 'All',
    styleLine: 'Line',
    styleFill: 'Filled',
    // {shown} is what is rendered, {total} is how many matched (the grid renders the first 180)
    count: 'Showing {shown} of {total}',
  },
  // Dialog helpers (maximize button in ArtFormDialog)
  dialog: {
    maximize: 'Maximize',
    restore: 'Restore',
  },
  // Table select (ArtTableSelect)
  tableSelect: {
    placeholder: 'Click to select',
    empty: 'No matching data',
    selected: '{count} selected',
  },
  // User picker (ArtUserPicker)
  userPicker: {
    title: 'Select people',
  },
  // Member drawer (ArtMemberDrawer, shared by role / dept)
  member: {
    title: 'Members',
    add: 'Add members',
    remove: 'Remove',
    removeConfirm: 'Remove "{name}"? The user is kept',
    tip: 'Only links change; other memberships stay',
    keywordPlaceholder: 'Search username / nickname',
    username: 'Username',
    nickname: 'Nickname',
    status: 'Status',
    enabled: 'Enabled',
    disabled: 'Disabled',
    empty: 'No members yet',
    added: 'Added {count} member(s)',
    removed: 'Removed {count} member(s)',
    skipped: '{count} member(s) skipped due to data permission',
    pickTitle: 'Select members to add',
    pickPlaceholder: 'Search by username or nickname',
  },
  // Upload (ArtUpload)
  upload: {
    pick: 'Choose files',
    dragTip: 'Drop files here, or click to choose',
    limit: 'At most {count} files',
    tooLarge: '"{name}" is over {size}MB and was skipped',
    start: 'Start upload',
    retry: 'Retry',
    remove: 'Remove',
    preview: 'Preview',
    done: 'Uploaded',
    failed: 'Upload failed',
    uploading: 'Uploading',
    processing: 'Processing…',
  },
}
