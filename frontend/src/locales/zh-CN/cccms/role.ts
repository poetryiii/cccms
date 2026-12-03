/**
 * 角色管理页。
 *
 * 与 `en-US/role.ts` 保持**完全一致的 key 集合**（`npm run i18n:check` 会校验）。
 */
export default {
  // 查询 / 左侧树 / 表格
  pleaseInput: '请输入',
  treeTitle: '角色层级',
  allRoles: '全部角色',
  onlyView: '仅看：{name} 及其下级',
  name: '角色名称',
  code: '角色标识',
  parent: '父角色',
  topRole: '顶级角色',
  dataScope: '数据范围',
  status: '状态',
  enabled: '启用',
  disabled: '禁用',

  // 成员抽屉标题：带上角色名，避免和部门成员混淆
  memberTitle: '「{name}」的成员',
  confirmDelete: '确定删除该角色？',

  // 新增 / 编辑表单
  createRole: '新增角色',
  editRole: '编辑角色',
  nameRequired: '请输入角色名称',
  codePlaceholder: '如 sale_manager',
  codeRequired: '请输入角色标识',
  parentTip: '只勾本角色独有节点，父节点自动继承',
  scopeAll: '全部数据',
  scopeDeptAndBelow: '本部门及以下',
  scopeDept: '本部门',
  scopeSelf: '仅本人',
  scopeCustom: '自定义规则',
  scopeCustomShort: '自定义',
  scopeTip: '基线档位，行级规则会叠加',
  permNodes: '权限节点',
  collapseAll: '全部折叠',
  expandAll: '全部展开',
  selectAll: '全选',
  clear: '清空',
  readonly: '只读',
  readonlyTip: '禁止写操作，不能设自身角色',
  scopeMap: '按模块档位',
  scopeMapAdd: '添加模块',
  scopeMapKeyPlaceholder: '表名或前缀，如 order_* / file',
  scopeMapTip: '一般留空；键为表名或 *',
  // 副本的默认名称（新建抽屉的「照哪个角色抄」在用）
  copyNameSuffix: '{name} 副本',

  // 新建角色：照哪个角色抄
  copyFrom: '照哪个角色抄',
  copyFromPlaceholder: '不抄，从零开始',
  copyFromTip: '勾选自身节点，名称自动补全',
  discardConfirm: '有未保存的修改，确定关闭吗？',

  // 保存后的授权体检（只提示，不拦截）
  healthTitle: '已保存，有几处需确认',

  // 业务资源授权
  resource: '资源授权',
  resourceTitle: '资源授权 — {name}',
  resourceType: '资源类型',
  resourceIds: '可访问的资源 ID',
  resourceIdsPlaceholder: '每行一个，留空=不限制',
  resourceSearchPlaceholder: '留空=不限制',
  resourceTip: '只收窄范围，档位照常生效',
  resourceSelectTip: '不选=不限制，选了只放行这些',
  resourceNoType: '无可用资源类型，需插件登记',
  resourceSaveSuccess: '资源授权已保存',

  // 按模块定档（勾选框太多时的快捷入口）
  tierTitle: '按模块定档',
  tierTip: '点一下勾选整个模块，可再微调',
  tierRead: '只读',
  tierWrite: '可改',
  tierManage: '全管',
  tierClear: '清空',
  tierCustom: '自定义',
  tierNone: '未授权',
  tierModule: '模块',
  tierLevel: '档位',
  tierFilter: '筛选模块',
  tierFilterEmpty: '没有匹配的模块',
  tierTreeTitle: '按钮级微调',

  // 角色权限对比（只读）
  compare: '权限对比',
  compareTitle: '角色权限对比',
  compareLeft: '基准角色',
  compareRight: '对照角色',
  compareCommon: '共同拥有 {count} 个节点',
  compareOnlyLeft: '仅「{name}」有',
  compareOnlyRight: '仅「{name}」有',
  compareSame: '两个角色的有效权限完全一致',
  compareScope: '数据范围',
  compareNoScopeDiff: '数据范围一致',
  compareNoValue: '未覆盖',
  compareNone: '没有差异',
  compareEmpty: '选择两个不同的角色开始对比',

  // 授权变更流水（只追加、不修改）
  grantLog: '授权流水',
  grantLogTitle: '授权变更流水 — {name}',
  grantLogTip: '只追加，所有变更都留痕',
  grantLogAction: '动作',
  grantLogEmpty: '还没有授权变更记录',
  grantLogOperator: '操作人',
  grantLogSelf: '角色本身',
  grantLogCopyFrom: '复制自「{name}」',
  grantLogActionCreate: '新建角色',
  grantLogActionDelete: '删除角色',
  grantLogActionGrant: '授予',
  grantLogActionRevoke: '收回',
  grantLogActionChange: '调整范围',
  grantLogNoValue: '未配置',

  // 提示
  entityLabel: '角色',
  saveSuccess: '保存成功',
  deleteSuccess: '删除成功',
}
