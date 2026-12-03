/**
 * Upstream upgrade page.
 *
 * The key set mirrors `zh-CN/upgrade.ts` exactly.
 * Version numbers, commit info and file paths are backend/Git-provided data and are
 * not kept here.
 */
export default {
  /* ---- Environment blocked (local development only) ---- */
  blockedTitle: 'Local development only',
  blockedDesc: '{reason}. Overwriting would corrupt production code',
  switchOffTitle: 'Upstream sync is turned off',
  switchOffDesc: '{reason}. Set CCCMS_UPGRADE_ENABLE=true in server/.env and restart',
  noGitTitle: 'git not detected',
  noGitDesc: 'Set the absolute git path in upgrade config',

  /* ---- Version overview ---- */
  current: 'Current',
  target: 'Target',
  noBaseline: 'No baseline yet',
  upstreamFiles: '{count} upstream file(s)',
  upToDate: 'Up to date',
  commitCount: '{count} commit(s)',
  notChecked: 'Not checked yet',
  statSafe: 'Safe to overwrite',
  statNew: 'New upstream',
  statPending: 'Conflicts to merge',
  statLines: 'Upstream code changes',

  /* ---- No baseline ---- */
  emptyBaseline: 'No baseline; local changes cannot be detected',
  initNow: 'Create baseline now',
  initTip: 'Records fingerprints to detect local changes',

  /* ---- Toolbar ---- */
  sourceLabel: 'Sync source',
  targetRefLabel: 'Target version',
  trackBranch: 'Tracking branch {name}',
  check: 'Check for updates',
  run: 'Upgrade now',
  forceLabel: 'Also overwrite {count} conflicting file(s)',
  forceHint: 'Unchecked: skipped, local version kept',
  forceAllLabel: 'Force-align to upstream (overwrite {local}, restore {deleted}, remove {removed})',
  forceAllHint: 'Every change is backed up first',
  lastRun: 'Last upgrade: {written} written, {removed} removed, {backed} backed up',
  backupDir: 'Backup directory: {path}',
  skipped: 'Skipped: {count} conflicting file(s)',
  maintenanceError: 'Post-sync failed: {error}',
  needReload: 'Code updated; restart the service to apply',

  /* ---- Change details ---- */
  filesTab: 'Changed files ({count})',
  commitsTab: 'Commits ({count})',
  filterChanged: 'Will be changed',
  filterAll: 'All',
  filterKept: 'Local only',
  localOnlyTip: '{count} local-only file(s), not changed',
  noFiles: 'No files to display',
  noCommits: 'No new commits',
  colFile: 'File',
  colKind: 'Category',
  colAdded: 'Added',
  colDeleted: 'Deleted',

  /* ---- Confirmation and messages ---- */
  defaultVersion: 'default version',
  initTitle: 'Create baseline',
  initConfirm: 'Baseline will use {base} of "{source}"',
  initSuccess: 'Baseline created ({ref}): {modified} changed, {localOnly} new',
  initSuccessFallback: 'Baseline created ({ref}, fell back: {fallback} missing): {modified} changed, {localOnly} new',
  runTitle: 'Confirm upgrade',
  runConfirmRef: 'Target version: {ref} ({commit})',
  runConfirmWrite: '{count} file(s) will be written / overwritten',
  runConfirmWriteRemove: '{write} file(s) will be written / overwritten and {remove} removed',
  runConfirmConflict: '{count} of them were also changed locally',
  runConfirmForceAll: 'Local customizations and deletions will also be overwritten',
  runConfirmBackup: 'Files are backed up first',
  runSuccess: 'Upgrade completed',
}
