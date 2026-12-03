/**
 * 通用按钮与全局提示。
 *
 * 与 `en-US/common.ts` 保持**完全一致的 key 集合**（`npm run i18n:check` 会校验）。
 */
export default {
  confirm: '确定',
  cancel: '取消',
  save: '保存',
  delete: '删除',
  create: '新增',
  edit: '编辑',
  search: '查询',
  reset: '重置',
  export: '导出',
  refresh: '刷新',
  back: '返回',
  tip: '提示',
  copy: '复制',
  copied: '已复制',
  // 布尔值展示（明细表的「是 / 否」列）
  yes: '是',
  no: '否',
  success: '操作成功',
  required: '必填',
  saved: '保存成功',
  deleted: '删除成功',
  close: '关闭',
  copyFailed: '复制失败',
  requestFailed: '请求失败',
  requestError: '请求错误 ({status})',
  // 后端没给 message 时按状态码兜底：比「请求错误 (429)」更能告诉用户该干什么
  rateLimited: '操作过于频繁，请稍后再试',
  forbiddenRequest: '无权限，请联系管理员分配',
  serverBusy: '服务暂时不可用，请稍后重试',
  networkError: '网络异常，请检查服务是否启动',
  loginExpired: '登录已失效，请重新登录',
  // 报错文案后缀：带上操作 ID，用户可直接到「日志 → 操作ID」检索
  actionIdSuffix: '（操作 {id}）',
  // 节点选择器（ArtNodePicker）内置文案，调用方无需感知
  nodePicker: {
    clear: '清空',
    expandAll: '全部展开',
    collapseAll: '全部折叠',
    selectAll: '全选',
    searchPlaceholder: '输入关键词搜索',
    searching: '搜索中…',
    noMatchUser: '没有匹配的用户',
  },
  // 图标选择器（ArtIconPicker）
  iconPicker: {
    placeholder: '请选择图标',
    search: '搜索图标名',
    empty: '没有匹配的图标',
    clear: '清除图标',
    loading: '正在加载 RemixIcon 图标库…',
    styleAll: '全部',
    styleLine: '线条',
    styleFill: '实心',
    // {shown} 是当前铺出来的数量，{total} 是匹配到的总数（网格只渲染前 180 个）
    count: '已显示 {shown}/{total} 个',
  },
  // 弹窗小控件（ArtFormDialog 的最大化按钮）
  dialog: {
    maximize: '最大化',
    restore: '还原',
  },
  // 下拉表格选择器（ArtTableSelect）
  tableSelect: {
    placeholder: '点击选择',
    empty: '没有符合条件的数据',
    selected: '已选 {count} 项',
  },
  // 人员选择弹窗（ArtUserPicker）
  userPicker: {
    title: '选择人员',
  },
  // 成员管理抽屉（ArtMemberDrawer，角色 / 部门共用）
  member: {
    title: '成员',
    add: '加入成员',
    remove: '移出',
    removeConfirm: '把「{name}」移出？不删除用户',
    tip: '只增删关联，不影响其他归属',
    keywordPlaceholder: '搜索用户名 / 昵称',
    username: '用户名',
    nickname: '昵称',
    status: '状态',
    enabled: '启用',
    disabled: '禁用',
    empty: '暂无成员',
    added: '已加入 {count} 名成员',
    removed: '已移除 {count} 名成员',
    skipped: '{count} 名成员因数据权限被跳过',
    pickTitle: '选择要加入的成员',
    pickPlaceholder: '输入用户名或昵称搜索',
  },
  // 上传（ArtUpload）
  upload: {
    pick: '选择文件',
    dragTip: '把文件拖到这里，或点击选择',
    limit: '最多 {count} 个文件',
    tooLarge: '「{name}」超过 {size}MB，已跳过',
    start: '开始上传',
    retry: '重试',
    remove: '移除',
    preview: '预览',
    done: '已上传',
    failed: '上传失败',
    uploading: '上传中',
    processing: '处理中…',
  },
}
