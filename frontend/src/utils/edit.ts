/**
 * 行内编辑的值规整（纯函数，便于单测）。
 *
 * 表格单元格里的控件返回值五花八门，直接塞回 `row[prop]` 再提交给接口很容易出事：
 *  - `el-input-number` 清空后是 `undefined`，序列化成 JSON 时字段直接消失（后端当成「不修改」）；
 *  - `el-date-picker` 给的是 `Date` 对象，`JSON.stringify` 之后是 UTC 字符串，
 *    比北京时间少 8 小时，跨零点就会差一天；
 *  - `el-switch` 在 `1/0` 与 `true/false` 之间有历史包袱。
 *
 * 所以提交前统一过一遍这里。
 */
import type { ArtTableEditType } from '@/types/table'

/** 日期格式化成 `yyyy-MM-dd`（按**本地时区**，不是 ISO 的 UTC） */
export function formatLocalDate(date: Date): string {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

/**
 * 把控件产出的值规整成可直接提交的形态。
 *
 * @param type  列的编辑类型
 * @param value 控件给的值（可能是 `undefined` / `Date` / 字符串数字）
 * @return 数字列返回 `number | null`，开关返回 `boolean`，日期返回 `yyyy-MM-dd` 字符串，其余返回字符串
 */
export function normalizeEditValue(type: ArtTableEditType | undefined, value: unknown): unknown {
  switch (type) {
    case 'number': {
      if (value === null || value === undefined || value === '') {
        return null
      }
      const num = Number(value)
      return Number.isFinite(num) ? num : null
    }
    case 'switch':
      return Boolean(value)
    case 'date': {
      if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : formatLocalDate(value)
      }
      return value === null || value === undefined ? null : String(value)
    }
    case 'select':
      // 下拉清空后是 ''，保持 '' 而不是 null：很多后端把 null 当「不修改」而把 '' 当「清空」
      return value === null || value === undefined ? '' : value
    default:
      return value === null || value === undefined ? '' : String(value)
  }
}

/**
 * 值是否真的变了。
 *
 * 用 `Object.is` 而不是 `===`：`NaN` 场景下两者行为不同，而无意义的「改成了 NaN」
 * 不应该触发一次保存请求。日期统一转成字符串再比，避免同一个时刻的两个 `Date` 实例被判为不等。
 */
export function isEditChanged(before: unknown, after: unknown): boolean {
  if (before instanceof Date || after instanceof Date) {
    const a = before instanceof Date ? formatLocalDate(before) : String(before ?? '')
    const b = after instanceof Date ? formatLocalDate(after) : String(after ?? '')
    return a !== b
  }
  if (before === null || before === undefined) {
    return !(after === null || after === undefined || after === '')
  }
  if (after === null || after === undefined) {
    return !(before === null || before === undefined || before === '')
  }
  return !Object.is(before, after)
}
