/**
 * 数据库备份 / 还原（F3）。
 *
 * 与 `en-US/cccms/backup.ts` 保持完全一致的 key 集合。
 * 文件名、错误原因、库名等均为后端下发数据，不在此维护。
 */
export default {
  /* ---- 工具栏 ---- */
  create: '立即备份',
  creating: '备份中，请勿关闭页面…',
  createTip: '同步执行，完成后出现在列表',
  deleteSelected: '删除所选',
  deleteNone: '请先勾选要删除的备份',
  engineTip: '无 mysqldump 时降级 PDO',

  /* ---- 表格 ---- */
  fileLabel: '归档文件',
  kindLabel: '类型',
  engineLabel: '引擎',
  sizeLabel: '大小',
  tableCount: '表数',
  durationLabel: '耗时',
  statusLabel: '状态',
  createdAt: '创建时间',
  lastError: '失败原因',

  /* ---- 类型 ---- */
  kindManual: '手工',
  kindCron: '定时',
  kindPreRestore: '还原前自动',

  /* ---- 状态 ---- */
  statusRunning: '进行中',
  statusDone: '完成',
  statusFailed: '失败',

  /* ---- 引擎 ---- */
  engineMysqldump: 'mysqldump',
  enginePdo: 'PDO',
  enginePdoTip: 'PDO 无跨表一致性，可能不一致',
  engineUnknown: '—',

  /* ---- 行内操作 ---- */
  download: '下载',
  downloadTip: '下载 .sql.gz，校验后传输',
  downloading: '正在下载备份…',
  restore: '还原',
  deleteConfirm: '删除所选备份？归档文件一并删除，不可恢复',
  deleteSuccess: '已删除 {count} 份备份',
  createSuccess: '备份完成：{name}（{size}）',

  /* ---- 还原 ---- */
  restoreTitle: '从备份还原',
  restoreWarning: '覆盖当前库且无法回滚，会先自动备份',
  restoreTables: '要还原的表',
  restoreTablesTip: '留空 = 整库还原',
  restoreAllTables: '全量还原（不选则还原整库）',
  restoreConfirm: '输入数据库名确认',
  restoreConfirmTip: '输入 {database} 确认',
  restoreSubmit: '确认还原',
  restoreDone: '{tables}表/{statements}语句',
  tablesLoading: '正在读取归档内容…',
  tablesEmpty: '归档里没有可还原的表',

  /* ---- 空态 ---- */
  empty: '暂无备份',
}
