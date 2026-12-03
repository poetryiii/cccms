/** 列表页公共类型 */
import type { PageResult } from '@/api/types'

export type { PageResult }

/** 列头筛选：枚举可选项 */
export interface ArtTableFilterOption {
  label: string
  /** 传给接口的原始值（多选时按逗号拼接） */
  value: string | number
}

/**
 * 列头筛选配置。
 *
 * - `enum`：列头弹层里的复选下拉框（可勾选多个选项，值按逗号拼接后发给接口）；
 * - `text`：列头弹层里的输入框，做模糊查询；
 * - `textarea`：多行输入框，用于请求参数 / 返回体这类 JSON 片段的关键字模糊查询；
 * - `date`：列头弹层里的日期范围选择器，分别写入起止两个字段（时间列专用）；
 * - `number`：单个数值（排序值、额度、阈值这类，后端要求数字类型）；
 * - `day`：单个日期（`YYYY-MM-DD`），区别于 `date` 的「范围 + 时分秒」；
 * - `switch`：三态开关（全部 / 是 / 否），写入 `'' | '1' | '0'`；
 * - `dict`：多选下拉，候选项来自后端字典（`dictType` 填字典标识），多值按逗号拼接。
 *
 * 后三种是为了少写 `#search-extra`：以前数值区间、开关、单日只能页面里手写控件，
 * 再自己往 query 里塞字段，等于把 `ArtTable` 已经做好的草稿态 / 联动 / 重置又实现一遍。
 */
export interface ArtTableColumnFilter {
  type: 'enum' | 'text' | 'textarea' | 'date' | 'number' | 'day' | 'switch' | 'dict'
  /** 枚举可选项（`type='enum'` 时必填；`type='dict'` 时作为字典缺失时的兜底） */
  options?: ArtTableFilterOption[]
  /**
   * 字典标识（`type='dict'` 时必填），对应后端 `dict_type.type`，如 `user_status`。
   *
   * 候选项由 `useDict` 拉取并缓存，页面不用再手写 options —— 后台改字典即生效。
   * 拉不到（后台未建该字典 / 接口失败）时回落到同一列上的 `options`，筛选不会变成空下拉。
   *
   * label 若命中语言包 key（内置字典按此约定存，如 `cccms.user.enabled`）会按当前语言渲染。
   */
  dictType?: string
  /** 写入 query 的字段名，默认取列的 `prop` */
  queryKey?: string
  /** 文本筛选输入框占位文案（`type='text'` / `'textarea'` 时可选） */
  placeholder?: string
  /** 多行输入框行数（`type='textarea'` 时可选，默认 3） */
  rows?: number
  /** 日期范围起始字段名（`type='date'` 时可选，默认 `start`） */
  startKey?: string
  /** 日期范围结束字段名（`type='date'` 时可选，默认 `end`） */
  endKey?: string
}

/** 行内编辑的控件类型 */
export type ArtTableEditType = 'input' | 'textarea' | 'number' | 'select' | 'switch' | 'date'

export interface ArtTableEditOption {
  label: string
  value: string | number | boolean
}

/**
 * 行内编辑配置（声明在列上即表示该列可编辑）。
 *
 * 刻意**不做**「整行表单校验」：表格里一次只改一个格子，校验到提交时才有意义，
 * 放在 `@cell-change` 里由页面决定（弹提示 / 标红 / 拒绝保存）比内置一套 rules 更可控。
 */
export interface ArtTableColumnEditable {
  /** 控件类型，默认 `input` */
  type?: ArtTableEditType
  /** 下拉选项（`type='select'` 时用；也可传字典选项） */
  options?: ArtTableEditOption[]
  /** 传给控件的额外 props（如 `precision`、`min`、`placeholder`） */
  props?: Record<string, unknown>
  /** 行级只读判断（如「已审核的行不能改」），返回 `true` 则点不进编辑态 */
  readonly?: (row: Record<string, any>) => boolean
}

export interface ArtTableColumn {
  /** 字段名 */
  prop: string
  /** 列标题 */
  label: string
  /**
   * 特殊列：
   *   - `'index'`：行序号（按 `(页码-1) * 每页条数 + 行号 + 1` 连续计算）。
   *
   * 以前要序号的页面各自写 `formatter`，跨页连续序号每页重算一遍，还常常忘了翻页要加偏移。
   * 声明 `type: 'index'` 即可，`prop` 仍需给一个唯一值（用于列设置的显隐记录）。
   */
  type?: 'index'
  width?: number | string
  minWidth?: number | string
  /**
   * 按内容自适应列宽：渲染后按「表头文字 + 单元格内容」的真实宽度定宽，
   * 声明里的 `width` 只在量宽完成前当首帧兜底（不当下限），下限只认 `minWidth`。
   *
   * 主要解决多语言下的宽度误差 —— 操作列按中文字数手写的 `width: 100 / 140`，
   * 切到英文（`Edit` / `Delete permanently`）就放不下，按钮被单元格裁掉一截；
   * 反过来中文估大了又会留一片空白。
   * 操作列（`slot: 'action'` 且固定）默认就会自适应，无需声明。
   *
   * 注意：用户在表头拖拽过的列宽优先级更高（用户意图优先），拖过一次后不再自动量；
   * 想恢复自动适配，用列设置里的「重置列宽」。空数据时不量（只量得到表头，会把列压窄）。
   */
  fitWidth?: boolean
  fixed?: boolean | 'left' | 'right'
  align?: 'left' | 'center' | 'right'
  /**
   * 列头排序。
   *
   * - `true`：el-table **本地**排序（仅当前页，分页列表不要用）；
   * - `'custom'`：**服务端**排序 —— 接口负责排序。页面用 `useTable` 时 ArtTable 会自动接管：
   *   点表头 → 写排序状态 → 回第 1 页 → 重新请求，页面零接线；
   *   未用 `useTable` 的页面仍需自己监听 `sort-change`。
   *   同时它也是「该列具备排序能力」的声明：列设置里只有这类列能勾选「排序」，
   *   计算列（分类名、统计数等）不要声明。
   */
  sortable?: boolean | 'custom'
  /** 具名插槽名：<template #xxx="{ row, value }">，不写则直接显示字段值 */
  slot?: string
  /**
   * 单元格格式化（与 el-table 的 formatter 同签名）。
   *
   * 展示口径（两位小数、百分号、千分位…）放在列定义里，比给每列写一个插槽省事，
   * 也不会出现「这一列格式化了、那一列忘了」。
   */
  formatter?: (row: Record<string, any>, column: unknown, cellValue: unknown, index: number) => string
  /** 锁定可见（如操作列、选择列） */
  lockVisible?: boolean
  /**
   * 默认是否显示。`false` = 初始隐藏（仍可在「列设置」里打开）。
   *
   * 与组件级 `defaultHidden` 等价，写在列上更直观；两者可混用（取并集）。
   * 仅在用户**从未调整过**本页列显隐时生效，之后以本地记录为准。
   */
  defaultShow?: boolean
  /**
   * 默认开启隐私遮罩：单元格先显示小眼睛，鼠标悬停才显示内容。
   *
   * 只是**初始值** —— 用户在列设置里动过隐私开关后，本地记录优先。
   * `lockVisible` 列（操作列等）不参与，避免把按钮藏起来。
   */
  defaultPrivacy?: boolean
  showOverflowTooltip?: boolean
  /** 列头筛选配置（配置后该列表头出现筛选入口） */
  filter?: ArtTableColumnFilter
  /**
   * 自绘列头的具名插槽：`<template #xxx="{ column, label }">`。
   *
   * 用于「把筛选条件放进列头」这类表头不是纯文字的列（如名称列头挂状态筛选）。
   * 与 `filter` 互斥：同时声明时以插槽为准（筛选 UI 由页面自己渲染）。
   * 插槽内容在页面作用域渲染，样式写在页面里即可。
   */
  headerSlot?: string
  /**
   * 行内编辑：声明后该列可点击进入编辑态。
   *
   * 与 `slot` 同时声明时，编辑态渲染控件、非编辑态渲染插槽；
   * 不声明 `slot` 时非编辑态显示 `formatter` 的结果（没有 formatter 就显示原值）。
   */
  editable?: ArtTableColumnEditable
}
