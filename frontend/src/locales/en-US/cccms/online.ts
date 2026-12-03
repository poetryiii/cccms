/**
 * Online session management page.
 *
 * The key set mirrors `zh-CN/online.ts` exactly (`npm run i18n:check` verifies this).
 * Username / nickname / IP / device come from user data or UA parsing and are not translated.
 */
export default {
  keywordLabel: 'Keyword',
  keywordPlaceholder: 'Account / nickname / IP / device / OS / browser',
  alert: 'Revokes tokens; the next request fails',
  user: 'User',
  device: 'Device',
  os: 'OS',
  browser: 'Browser',
  loginAt: 'Login time',
  lastActive: 'Last active',
  expireAt: 'Session expires',
  kick: 'Force offline',
  kickUser: 'Offline all sessions',
  kickConfirm: 'Force this session of "{name}" offline?',
  kickUserTitle: 'Force user offline',
  kickUserConfirm: 'All sessions of "{name}" will be invalidated. Continue?',
  kickSuccess: 'Forced offline',
  kickUserSuccess: 'Forced {count} session(s) offline',
}
