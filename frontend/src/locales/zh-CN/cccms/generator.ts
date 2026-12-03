/**
 * 代码生成器页。
 *
 * 与 `en-US/generator.ts` 保持**完全一致的 key 集合**（`npm run i18n:check` 会校验）。
 * 数据表名 / 表注释等由用户数据或数据库带出，不在语言包内。
 */
export default {
  /* ---- 未启用（页面直接显示，不弹窗）---- */
  disabledEnvTitle: '仅本地开发可用',
  disabledEnvDesc: '{reason}。生成会改坏线上代码',
  disabledSwitchTitle: '代码生成器已关闭',
  disabledSwitchDesc: '{reason}。改 .env 开关后重启',
  alertTitle: '会直接写磁盘并登记菜单',
  alertDesc: '默认不覆盖，生成后执行 {cmd}',
  configTitle: '生成配置',
  tableLabel: '数据表',
  tablePlaceholder: '请选择数据表',
  tableRequired: '请选择数据表',
  pluginLabel: '插件名',
  pluginPlaceholder: '如 cccms 或业务插件名',
  pluginRequired: '请输入插件名',
  moduleLabel: '模块名',
  modulePlaceholder: '留空则按表名推导',
  titleLabel: '模块标题',
  titlePlaceholder: '如 商品',
  titleRequired: '请输入模块标题',
  overwriteLabel: '覆盖文件',
  overwriteText: '允许覆盖已存在的文件',
  preview: '预览',
  generate: '生成代码',
  fieldsTitle: '字段（{count}）',
  colName: '字段',
  colType: '类型',
  colComment: '注释',
  colPrimary: '主键',
  yes: '是',
  previewTitle: '生成预览（{count} 个文件）',
  resultTitle: '生成结果',
  resultMenu: '已登记菜单：{path}（{slug}）',
  resultSnippet: '粘贴到 {file} 以纳入声明：',
  generateSuccess: '已生成，请执行 cccms:refresh',
}
