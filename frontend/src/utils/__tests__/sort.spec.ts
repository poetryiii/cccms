import { describe, expect, it } from 'vitest'
import { cycleSortRule, sortRows, type SortRule } from '@/utils/sort'

interface Row {
  id: number
  name: string
  status: string
  score?: number | null
}

const ROWS: Row[] = [
  { id: 1, name: 'item10', status: '停用', score: 30 },
  { id: 2, name: 'item2', status: '启用', score: null },
  { id: 3, name: '北京', status: '启用', score: 10 },
  { id: 4, name: '阿里', status: '停用', score: 20 },
  { id: 5, name: 'item1', status: '启用', score: 10 },
]

const ids = (rows: Row[]): number[] => rows.map((row) => row.id)

describe('多列排序：sortRows', () => {
  it('不给规则时原样返回（同一个数组引用，页面不用为「没排序」付一次拷贝）', () => {
    expect(sortRows(ROWS, [])).toBe(ROWS)
  })

  it('字符串排序是数字感知的：item2 在 item10 前面', () => {
    const names = sortRows(ROWS, [{ prop: 'name', order: 'asc' }]).map((row) => row.name)
    // 断言相对顺序：不依赖中文拼音的具体排序结果（locales 差异会让绝对顺序变）
    expect(names.indexOf('item1')).toBeLessThan(names.indexOf('item2'))
    expect(names.indexOf('item2')).toBeLessThan(names.indexOf('item10'))
  })

  it('数字升序 / 降序', () => {
    expect(sortRows(ROWS, [{ prop: 'score', order: 'asc' }]).map((row) => row.score)).toEqual([10, 10, 20, 30, null])
    expect(sortRows(ROWS, [{ prop: 'score', order: 'desc' }]).map((row) => row.score)).toEqual([30, 20, 10, 10, null])
  })

  it('空值始终排最后，不随升降序翻转', () => {
    const ascLast = sortRows(ROWS, [{ prop: 'score', order: 'asc' }]).at(-1)
    const descLast = sortRows(ROWS, [{ prop: 'score', order: 'desc' }]).at(-1)
    expect(ascLast?.id).toBe(2)
    expect(descLast?.id).toBe(2)
  })

  it('多级规则：先分组，再在组内按第二列排', () => {
    const rules: SortRule[] = [
      { prop: 'status', order: 'asc' },
      { prop: 'score', order: 'asc' },
    ]
    const sorted = sortRows(ROWS, rules)

    // 同一状态的行必须相邻（不依赖中文拼音的具体顺序，只验证「分组」这件事）
    const groups = sorted.map((row) => row.status).filter((status, index, all) => status !== all[index - 1])
    expect(groups).toHaveLength(2)

    // 组内第二列生效
    expect(sorted.filter((row) => row.status === '启用').map((row) => row.score)).toEqual([10, 10, null])
    expect(sorted.filter((row) => row.status === '停用').map((row) => row.score)).toEqual([20, 30])
  })

  it('所有规则相等时保持接口给的顺序（稳定）', () => {
    const same = [
      { id: 11, status: 'a' },
      { id: 12, status: 'a' },
      { id: 13, status: 'a' },
    ]
    expect(ids(sortRows(same as Row[], [{ prop: 'status', order: 'desc' }]))).toEqual([11, 12, 13])
  })

  it('不修改原数组', () => {
    const before = ids(ROWS)
    sortRows(ROWS, [{ prop: 'score', order: 'desc' }])
    expect(ids(ROWS)).toEqual(before)
  })
})

describe('多列排序：表头点击循环', () => {
  it('无 → 升序 → 降序 → 无', () => {
    let rules = cycleSortRule([], 'score')
    expect(rules).toEqual([{ prop: 'score', order: 'asc' }])
    rules = cycleSortRule(rules, 'score')
    expect(rules).toEqual([{ prop: 'score', order: 'desc' }])
    rules = cycleSortRule(rules, 'score')
    expect(rules).toEqual([])
  })

  it('追加模式：保留其它列规则', () => {
    const rules = cycleSortRule([{ prop: 'status', order: 'asc' }], 'score', true)
    expect(rules).toEqual([
      { prop: 'status', order: 'asc' },
      { prop: 'score', order: 'asc' },
    ])
  })

  it('替换模式：只保留被点的那一列', () => {
    const rules = cycleSortRule([{ prop: 'status', order: 'asc' }], 'score', false)
    expect(rules).toEqual([{ prop: 'score', order: 'asc' }])
  })

  it('取消非最后一列时，其它列保持原有先后顺序', () => {
    const rules = cycleSortRule(
      [
        { prop: 'status', order: 'desc' },
        { prop: 'score', order: 'desc' },
      ],
      'status',
    )
    expect(rules).toEqual([{ prop: 'score', order: 'desc' }])
  })
})
