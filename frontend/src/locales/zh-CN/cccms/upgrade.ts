/**
 * 上游升级页。
 *
 * 与 `en-US/upgrade.ts` 保持**完全一致的 key 集合**。
 * 版本号、提交信息、文件路径等均为后端/Git 下发数据，不在此维护。
 */
export default {
  /* ---- 环境拦截（仅本地开发环境可用）---- */
  blockedTitle: '仅本地开发可用',
  blockedDesc: '线上为构建产物，覆盖会改坏代码',
  switchOffTitle: '上游同步已关闭',
  switchOffDesc: '在 .env 开启后重启',
  noGitTitle: '未检测到 git',
  noGitDesc: '在升级配置里填 git 绝对路径',

  /* ---- 版本概览 ---- */
  current: '当前',
  target: '目标',
  noBaseline: '未建立基线',
  upstreamFiles: '上游 {count} 个文件',
  upToDate: '已是最新',
  commitCount: '{count} 个提交',
  notChecked: '尚未检查',
  statSafe: '可安全覆盖',
  statNew: '上游新增',
  statPending: '冲突待合并',
  statLines: '上游代码改动',

  /* ---- 未建立基线 ---- */
  emptyBaseline: '未建基线，无法识别本地改动',
  initNow: '立即建立基线',
  initTip: '记录指纹，用于识别本地改动',

  /* ---- 操作栏 ---- */
  sourceLabel: '同步源',
  targetRefLabel: '目标版本',
  trackBranch: '跟踪分支 {name}',
  check: '检查更新',
  run: '立即升级',
  forceLabel: '同时覆盖 {count} 个冲突文件',
  forceHint: '不勾选则跳过，保留本地版本',
  forceAllLabel: '强制对齐上游（会覆盖本地改动）',
  forceAllHint: '改动会先备份',
  lastRun: '写{written} 删{removed}',
  backupDir: '备份目录：{path}',
  skipped: '跳过：{count} 个冲突文件',
  maintenanceError: '后置同步失败：{error}',
  needReload: '代码已更新，请重启服务生效',

  /* ---- 变更明细 ---- */
  filesTab: '变更文件（{count}）',
  commitsTab: '提交记录（{count}）',
  filterChanged: '会被改动',
  filterAll: '全部',
  filterKept: '仅本地保留',
  localOnlyTip: '本地独有 {count} 个，不改动',
  noFiles: '没有需要展示的文件',
  noCommits: '没有新的提交记录',
  colFile: '文件',
  colKind: '分类',
  colAdded: '增加',
  colDeleted: '删除',

  /* ---- 确认与提示 ---- */
  defaultVersion: '默认版本',
  initTitle: '建立基线',
  initConfirm: '将以 {base} 建立基线',
  initSuccess: '改{modified}，新{localOnly}',
  initSuccessFallback: '回退{fallback}，改{modified}',
  runTitle: '确认升级',
  runConfirmRef: '目标版本：{ref}（{commit}）',
  runConfirmWrite: '将写入 / 覆盖 {count} 个文件',
  runConfirmWriteRemove: '写 {write} 个，删 {remove} 个',
  runConfirmConflict: '其中 {count} 个本地也改过',
  runConfirmForceAll: '会覆盖本地定制与删除',
  runConfirmBackup: '覆盖前自动备份',
  runSuccess: '升级完成',
}
