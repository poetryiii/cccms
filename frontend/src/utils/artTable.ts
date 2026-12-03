/**
 * `ArtTable` 的纯函数工具（列筛选字段名 / 候选项 / 量宽类名 / 单元格文本）。
 *
 * 为什么单独放 `utils`：拆分后这些判断要同时被 `useArtTable`（组合逻辑）和
 * `art-table/` 下的子组件（渲染层）使用。放在任何一侧都会形成「子组件 → composable」
 * 或「composable → 组件」的反向依赖；纯函数放这里，两边都能引，也便于单测。
 */
import { dictLabel } from '@/composables/useDict'
import type { ArtTableColumn, ArtTableFilterOption } from '@/types/table'

/** 量宽结果的兜底下限（列上没声明 `minWidth` 时用），太窄的列按钮会挤成一团 */
export const FIT_MIN_WIDTH = 80

/** 量宽时单元格左右边框 + 一点余量，避免量出来的宽度刚好把内容顶到边缘 */
export const FIT_GUTTER = 2

/** 单列最多量多少个单元格：树表展开后行数可能上千，全量克隆不划算 */
export const MAX_MEASURE_CELLS = 300

/** 回收站操作列的兜底宽度（量出真实宽度前先用它） */
export const RECYCLE_ACTION_WIDTH = 130

/** 回收站操作列没有 `prop`（由表格自己渲染），单独给一个固定的量宽 key */
export const RECYCLE_FIT_KEY = 'recycle-action'

/**
 * 多选类筛选：`enum`（页面声明选项）与 `dict`（后端字典）。
 * 两者的草稿态、拼接规则、列头弹层完全一致，只差「候选项从哪来」。
 */
export function isMultiFilter(col: ArtTableColumn): boolean {
  return col.filter?.type === 'enum' || col.filter?.type === 'dict'
}

/** 列筛选写入 query 的字段名：默认与列 prop 同名 */
export function filterKeyOf(col: ArtTableColumn): string {
  return col.filter?.queryKey ?? col.prop
}

/** 日期范围的起止字段名（时间列筛选固定写 start / end） */
export function startKeyOf(col: ArtTableColumn): string {
  return col.filter?.startKey ?? 'start'
}

export function endKeyOf(col: ArtTableColumn): string {
  return col.filter?.endKey ?? 'end'
}

/** 表头对齐：跟随列的 align，保证「标题居中 / 靠右」时漏斗图标依然贴右 */
export function headAlignOf(col: ArtTableColumn): 'left' | 'center' | 'right' {
  return col.align ?? 'left'
}

/**
 * 候选项来源：字典列读后端拉取的结果，其它列读页面声明。
 *
 * 字典列读不到数据（后台还没建该字典 / 拉取失败）时回落到列上声明的 `options`：
 * 迁移成字典不会让筛选突然变成空下拉，后台配好字典后自动以字典为准。
 * 字典 label 走 `dictLabel()`，内置字典存的是语言包 key，能跟着切语言。
 */
export function optionsOf(
  col: ArtTableColumn,
  dictOptions: Record<string, ArtTableFilterOption[]>,
): ArtTableFilterOption[] {
  if (col.filter?.type === 'dict') {
    const list = dictOptions[col.prop] ?? []
    if (list.length) {
      return list.map((opt) => ({ ...opt, label: dictLabel(opt.label) }))
    }
  }

  return col.filter?.options ?? []
}

/**
 * 该列是否参与自适应列宽：
 *  - 列上显式声明 `fitWidth: true`；
 *  - 操作列（`slot: 'action'` 且固定）默认参与 —— 它就是被多语言坑得最狠的那一列。
 */
export function isFitWidth(col: ArtTableColumn): boolean {
  return col.fitWidth ?? (col.slot === 'action' && Boolean(col.fixed))
}

/** 单元格标记类名：`prop` 里可能带点号（`user.name`），类名里统一换成下划线 */
export function fitClassOf(key: string): string {
  return `art-fit-${key.replace(/[^A-Za-z0-9_-]/g, '_')}`
}

/** 量宽的下限：页面声明了 `minWidth` 就用它（数字或 `'120px'`），否则用默认最小值 */
export function declaredMinWidthOf(col: ArtTableColumn): number {
  const raw = col.minWidth
  if (typeof raw === 'number') {
    return raw
  }
  if (typeof raw === 'string') {
    const parsed = Number.parseFloat(raw)

    return Number.isFinite(parsed) ? parsed : FIT_MIN_WIDTH
  }

  return FIT_MIN_WIDTH
}

/** 单元格展示文本：有 formatter 走 formatter，否则原值转字符串（null / undefined 显示空） */
export function cellTextOf(col: ArtTableColumn, row: Record<string, unknown>, index: number): string {
  const value = row[col.prop]
  if (col.formatter) {
    return col.formatter(row, null, value, index)
  }

  return value === null || value === undefined ? '' : String(value)
}

/**
 * 筛选草稿：顶部搜索区与列头弹层各持一份（同一结构，互不干扰）。
 *
 * 直接传 reactive 对象而不是 v-model：草稿是「一张表上的输入框值」，
 * 逐项 emit 会让父组件变成一大堆中转代码，而对象本身已经在 composable 里创建，
 * 子组件改属性即可（与拆分前的行为一致）。
 */
export interface FilterDrafts {
  text: Record<string, string>
  enum: Record<string, (string | number)[]>
  date: Record<string, [string, string] | null>
}
