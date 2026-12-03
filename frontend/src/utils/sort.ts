/**
 * 多列排序（纯函数 + 单测）。
 *
 * 为什么前端自己排：`el-table` 的 `sortable` 只支持**单列**，`sortable="custom"`
 * 又把排序推给后端；而一次性拉全量的表格（树表、字典明细、配置项）需要
 * 「先按状态、再按名称」这种多级排序，后端接口未必支持。
 *
 * 只适用于**本地已有全量数据**的表格。分页在服务端时不要用 —— 前端只能排当前页，
 * 翻页就会露馅（这一点在 `ArtTable` 的 `sortable` 注释里也写了）。
 */

export interface SortRule {
  prop: string
  order: 'asc' | 'desc'
}

/** 空值统一排最后：升序降序都不该让空行占据首屏 */
function isBlank(value: unknown): boolean {
  return value === null || value === undefined || value === ''
}

/**
 * 基础比较：数字按数值，字符串按中文拼音 + 数字感知（`item2` 排在 `item10` 前）。
 */
export function compareValues(a: unknown, b: unknown): number {
  if (typeof a === 'number' && typeof b === 'number') {
    return a - b
  }
  if (typeof a === 'boolean' && typeof b === 'boolean') {
    return Number(a) - Number(b)
  }
  return String(a).localeCompare(String(b), 'zh-Hans-CN', { numeric: true, sensitivity: 'base' })
}

/**
 * 按规则排序，返回新数组（不改原数组，避免打乱页面对源数据的引用）。
 *
 * @param rows  源数据
 * @param rules 排序规则，先按第一条，相等时看下一条
 */
export function sortRows<T extends object>(rows: T[], rules: SortRule[]): T[] {
  if (rules.length === 0) {
    return rows
  }

  // 先按 rowKey 记下原位置：Array.prototype.sort 在 V8 里虽然稳定，
  // 但「所有规则都相等」时也要能回到接口给的顺序，不能靠引擎实现保证。
  const indexed = rows.map((row, index) => ({ row, index }))

  indexed.sort((left, right) => {
    for (const rule of rules) {
      // `T extends object` 而不是 `Record<string, any>`：调用方传的是 interface 行类型，
      // interface 没有隐式索引签名，放宽成 object 再在取值处收窄，才不会逼调用方做断言。
      const a = (left.row as Record<string, unknown>)[rule.prop]
      const b = (right.row as Record<string, unknown>)[rule.prop]
      const aBlank = isBlank(a)
      const bBlank = isBlank(b)
      if (aBlank && bBlank) {
        continue
      }
      // 空值固定在最后，不受升降序影响
      if (aBlank) {
        return 1
      }
      if (bBlank) {
        return -1
      }
      const result = compareValues(a, b)
      if (result !== 0) {
        return rule.order === 'asc' ? result : -result
      }
    }
    return left.index - right.index
  })

  return indexed.map((item) => item.row)
}

/**
 * 点表头的循环：无 → 升序 → 降序 → 无。
 *
 * @param rules  当前规则
 * @param prop   被点的列
 * @param append `true` 表示追加到已有规则后面（按住 Shift 的多列排序），
 *               `false` 表示替换掉其它规则（单列排序）
 */
export function cycleSortRule(rules: SortRule[], prop: string, append = true): SortRule[] {
  const current = rules.find((rule) => rule.prop === prop)

  if (!current) {
    const rule: SortRule = { prop, order: 'asc' }
    return append ? [...rules, rule] : [rule]
  }
  if (current.order === 'asc') {
    const rule: SortRule = { prop, order: 'desc' }
    return append ? rules.map((item) => (item.prop === prop ? rule : item)) : [rule]
  }
  // 已经是降序：再点一次取消该列
  return rules.filter((rule) => rule.prop !== prop)
}
