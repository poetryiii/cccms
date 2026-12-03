/**
 * 部门管理页。
 *
 * 与 `en-US/dept.ts` 保持**完全一致的 key 集合**（`npm run i18n:check` 会校验）。
 * 部门名称、负责人等由用户录入的数据不在语言包内。
 */
export default {
  treeTitle: '组织架构',
  filteredLabel: '仅看：{name}',
  treeTip: '点「新增子部门」挂载下级',
  recycleLabel: '部门',
  allDepts: '全部部门',
  topLevel: '顶级',
  enabled: '启用',
  disabled: '禁用',
  addChild: '新增子部门',
  deleteConfirm: '确定删除该部门？',
  createTitle: '新增部门',
  editTitle: '编辑部门',
  parentLabel: '上级部门',
  nameLabel: '部门名称',
  namePlaceholder: '请输入部门名称',
  nameRequired: '请输入部门名称',
  leaderLabel: '负责人',
  leaderPlaceholder: '请输入负责人',
  phoneLabel: '联系电话',
  phonePlaceholder: '请输入联系电话',
  emailLabel: '邮箱',
  emailPlaceholder: '请输入邮箱',
  sortLabel: '排序',
  statusLabel: '状态',
  // 成员抽屉标题：带上部门名，避免和角色成员混淆
  memberTitle: '「{name}」的成员',
  saveSuccess: '保存成功',
  deleteSuccess: '删除成功',
}
