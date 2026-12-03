/**
 * Database backup / restore (F3).
 *
 * Key set must stay **exactly identical** to `zh-CN/cccms/backup.ts`.
 */
export default {
  /* ---- toolbar ---- */
  create: 'Back up now',
  creating: 'Backing up, keep this page open…',
  createTip: 'Runs synchronously; the archive appears when done',
  deleteSelected: 'Delete selected',
  deleteNone: 'Select the backups to delete first',
  engineTip: 'Falls back to PDO export without mysqldump',

  /* ---- table ---- */
  fileLabel: 'Archive',
  kindLabel: 'Type',
  engineLabel: 'Engine',
  sizeLabel: 'Size',
  tableCount: 'Tables',
  durationLabel: 'Duration',
  statusLabel: 'Status',
  createdAt: 'Created at',
  lastError: 'Error',

  /* ---- kinds ---- */
  kindManual: 'Manual',
  kindCron: 'Scheduled',
  kindPreRestore: 'Pre-restore',

  /* ---- statuses ---- */
  statusRunning: 'Running',
  statusDone: 'Done',
  statusFailed: 'Failed',

  /* ---- engines ---- */
  engineMysqldump: 'mysqldump',
  enginePdo: 'PDO',
  enginePdoTip: 'PDO has no cross-table snapshot; may be inconsistent',
  engineUnknown: '—',

  /* ---- row actions ---- */
  download: 'Download',
  downloadTip: 'Download .sql.gz after the sha256 check',
  downloading: 'Downloading the backup…',
  restore: 'Restore',
  deleteConfirm: 'Delete the selected backups? Archives are removed and cannot be recovered.',
  deleteSuccess: 'Deleted {count} backup(s)',
  createSuccess: 'Backup completed: {name} ({size})',

  /* ---- restore ---- */
  restoreTitle: 'Restore from backup',
  restoreWarning: 'Overwrites current data and cannot be rolled back; a backup is taken first',
  restoreTables: 'Tables to restore',
  restoreTablesTip: 'Leave empty for a full restore',
  restoreAllTables: 'Full restore (whole database when empty)',
  restoreConfirm: 'Type the database name to confirm',
  restoreConfirmTip: 'Type {database} to confirm',
  restoreSubmit: 'Restore now',
  restoreDone: '{tables} table(s) / {statements} statement(s)',
  tablesLoading: 'Reading archive…',
  tablesEmpty: 'The archive contains no restorable tables',

  /* ---- empty ---- */
  empty: 'No backups',
}
