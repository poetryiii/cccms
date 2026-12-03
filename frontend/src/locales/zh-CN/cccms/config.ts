/**
 * 系统配置页。
 *
 * 与 `en-US/config.ts` 保持**完全一致的 key 集合**。
 * 配置项标题（`title`）、备注（`remark`）、分组名（`group_label`）与配置值均由后端按请求语言翻译下发，不在此维护。
 */
export default {
  pageTitle: '系统配置',
  totalCount: '共 {count} 项',
  pluginSystem: '系统',
  /** 插件项在 sys_config 里没有值时：实际生效的是 db/config.php 的声明默认值 */
  notConfigured: '未设置',
  /** 仅平台超管可改（后端会整批拒绝非超管提交这类键） */
  adminOnly: '仅超管',
  /** 插件展示名：键是 sys_config.plugin（插件目录名），未登记时回退显示原名 */
  plugin: {
    cccms: '框架',
  },
  dirtyCount: '{count} 项未保存',
  searchPlaceholder: '搜索配置项 / 键名',
  discard: '放弃修改',
  saveCount: '保存（{count}）',
  all: '全部',
  ungrouped: '未分组',
  noMatch: '没有匹配的配置项',
  empty: '暂无配置项',
  selectPlaceholder: '请选择',
  inputPlaceholder: '请输入',
  wmVarHint: '常用变量（点击插入）：',
  passwordPlaceholder: '留空=不修改，加密存储',
  discarded: '已放弃未保存的修改',
  savedCount: '已保存 {count} 项',
  copied: '已复制：{name}',
  copyFailed: '复制失败，请手动选择',
  leaveTitle: '未保存的修改',
  leaveConfirm: '有未保存的修改，确定离开吗？',
  leaveConfirmButton: '离开',
  stayButton: '留在本页',

  // 版本回滚
  rollback: '回滚上一版',
  rollbackConfirm: '回滚上一版？将覆盖 {name} 的当前值',
  rollbackAvailable: '可回滚',
  rolledBack: '已回滚到上一版',
  rollbackFailed: '回滚失败',
}
