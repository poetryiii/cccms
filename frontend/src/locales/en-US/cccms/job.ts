/**
 * Task center · job queue (F5).
 *
 * Key set must stay **exactly identical** to `zh-CN/cccms/job.ts`.
 */
export default {
  /* ---- tabs ---- */
  tabTasks: 'Cron jobs',
  tabJobs: 'Job queue',
  tabTip: 'Linux/macOS only; no queue fallback',

  /* ---- stat cards ---- */
  statsPending: 'Pending',
  statsRunning: 'Running',
  statsRetry: 'Retrying',
  statsDead: 'Dead',
  statsDone: 'Succeeded',
  statsTotal: 'Total',
  heartbeat: 'Consumer heartbeat',
  heartbeatNever: 'No heartbeat',
  heartbeatTip: 'No heartbeat = the consumer is not running',
  heartbeatAgo: '{n}s ago',

  /* ---- query / table ---- */
  queueLabel: 'Queue',
  queueAll: 'All queues',
  targetLabel: 'Target',
  targetFilter: 'Class name',
  statusLabel: 'Status',
  attempts: 'Attempts',
  availableAt: 'Available at',
  createdAt: 'Created at',
  lastError: 'Last error',
  payload: 'Payload',
  refresh: 'Refresh',

  /* ---- statuses ---- */
  statusPending: 'Pending',
  statusRunning: 'Running',
  statusDone: 'Succeeded',
  statusRetry: 'Failed, retrying',
  statusDead: 'Dead',

  /* ---- row actions ---- */
  logs: 'Logs',
  retry: 'Retry',
  retryConfirm: 'Clear attempts and run it again?',
  retryTip: 'Only applies to jobs that have not succeeded',
  deleteConfirm: 'Delete the selected jobs? Their logs are removed too.',
  // Dead letters and bulk replay
  deadOnly: 'Dead letters only',
  replaySelected: 'Replay selected',
  replayConfirm: '{count} job(s) will run again with side effects repeated. Continue?',
  replaySuccess: 'Replayed {count}, skipped {skipped}',
  replayNone: 'Select the jobs to replay first',

  deleteSelected: 'Delete selected',
  deleteNone: 'Select the jobs to delete first',
  deleteOnlyFinished: 'Only succeeded or dead jobs can be deleted',
  deleteSuccess: 'Deleted {count} job(s)',

  /* ---- execution log drawer ---- */
  logsTitle: 'Execution logs - #{id}',
  logAttempt: 'Attempt {n}',
  logAttemptLabel: 'Attempt',
  logResult: 'Result',
  logSuccess: 'Success',
  logFailed: 'Failed',
  logCost: 'Cost (ms)',
  logOutput: 'Output',
  logTime: 'Time',
  logEmpty: 'This job has no execution records yet',
  detailTarget: 'Target',
  detailQueue: 'Queue',
  detailUniqueKey: 'Idempotency key',
  detailAvailable: 'Available at',
  detailReserved: 'Reserved at',
  detailFinished: 'Finished at',
  detailAttempts: 'Attempts',
  detailCreated: 'Created at',
  detailUpdated: 'Updated at',
  detailLastError: 'Last error',
  detailPayload: 'Payload',
  detailNone: '—',

  /* ---- empty ---- */
  empty: 'No jobs',
}
