import { describe, expect, it } from 'vitest'
import {
  FIT_MIN_WIDTH,
  cellTextOf,
  declaredMinWidthOf,
  endKeyOf,
  filterKeyOf,
  fitClassOf,
  isFitWidth,
  isMultiFilter,
  optionsOf,
  startKeyOf,
} from '@/utils/artTable'
import type { ArtTableColumn } from '@/types/table'

/**
 * `ArtTable` 拆分后从组件里抽出的纯函数。
 *
 * 这些判断同时被 `useArtTable`（逻辑）和 `art-table/` 下的子组件（渲染）使用，
 * 一旦口径漂移，表现是「搜索区能筛、列头筛不了」这类极难复现的错位 ——
 * 所以按「默认值 / 覆盖值 / 兜底」三档各钉一条。
 */
function col(partial: Partial<ArtTableColumn> & { prop: string }): ArtTableColumn {
  return { label: partial.prop, ...partial }
}

describe('artTable 筛选字段名', () => {
  it('默认取列 prop，queryKey 覆盖时以声明的为准', () => {
    expect(filterKeyOf(col({ prop: 'username' }))).toBe('username')
    expect(filterKeyOf(col({ prop: 'username', filter: { type: 'text', queryKey: 'keyword' } }))).toBe('keyword')
  })

  it('日期范围起止字段默认 start / end，可分别覆盖', () => {
    const plain = col({ prop: 'login_time', filter: { type: 'date' } })
    expect([startKeyOf(plain), endKeyOf(plain)]).toEqual(['start', 'end'])

    const custom = col({
      prop: 'login_time',
      filter: { type: 'date', startKey: 'begin_at', endKey: 'finish_at' },
    })
    expect([startKeyOf(custom), endKeyOf(custom)]).toEqual(['begin_at', 'finish_at'])
  })

  it('枚举与字典同属多选类筛选，文本 / 日期不是', () => {
    expect(isMultiFilter(col({ prop: 'a', filter: { type: 'enum' } }))).toBe(true)
    expect(isMultiFilter(col({ prop: 'a', filter: { type: 'dict', dictType: 'user_status' } }))).toBe(true)
    expect(isMultiFilter(col({ prop: 'a', filter: { type: 'text' } }))).toBe(false)
    expect(isMultiFilter(col({ prop: 'a', filter: { type: 'date' } }))).toBe(false)
    expect(isMultiFilter(col({ prop: 'a' }))).toBe(false)
  })
})

describe('artTable 候选项', () => {
  const fallback = [
    { label: '启用', value: 1 },
    { label: '停用', value: 0 },
  ]

  it('字典列优先用后端拉到的选项', () => {
    const column = col({ prop: 'status', filter: { type: 'dict', dictType: 'user_status', options: fallback } })

    expect(optionsOf(column, { status: [{ label: '正常', value: 1 }] })).toEqual([{ label: '正常', value: 1 }])
  })

  it('字典还没拉到（或后台没配）时回落到列上声明的 options，不会变成空下拉', () => {
    const column = col({ prop: 'status', filter: { type: 'dict', dictType: 'user_status', options: fallback } })

    expect(optionsOf(column, {})).toEqual(fallback)
  })

  it('非字典列直接读列声明；没有 filter 时为空数组', () => {
    expect(optionsOf(col({ prop: 'status', filter: { type: 'enum', options: fallback } }), {})).toEqual(fallback)
    expect(optionsOf(col({ prop: 'name' }), {})).toEqual([])
  })
})

describe('artTable 自适应列宽', () => {
  it('操作列（slot=action 且固定）默认参与自适应，其它列默认不参与', () => {
    expect(isFitWidth(col({ prop: 'action', slot: 'action', fixed: 'right' }))).toBe(true)
    // 没固定的操作列不默认参与：它是可以换行铺开的普通列
    expect(isFitWidth(col({ prop: 'action', slot: 'action' }))).toBe(false)
    expect(isFitWidth(col({ prop: 'name' }))).toBe(false)
    // 显式声明优先
    expect(isFitWidth(col({ prop: 'name', fitWidth: true }))).toBe(true)
    expect(isFitWidth(col({ prop: 'action', slot: 'action', fixed: 'right', fitWidth: false }))).toBe(false)
  })

  it('量宽类名把 prop 里的点号等非法字符换成下划线', () => {
    expect(fitClassOf('action')).toBe('art-fit-action')
    expect(fitClassOf('user.name')).toBe('art-fit-user_name')
  })

  it('下限只认 minWidth（数字 / 带单位字符串 / 非法值回落默认）', () => {
    expect(declaredMinWidthOf(col({ prop: 'a' }))).toBe(FIT_MIN_WIDTH)
    expect(declaredMinWidthOf(col({ prop: 'a', minWidth: 160 }))).toBe(160)
    expect(declaredMinWidthOf(col({ prop: 'a', minWidth: '120px' }))).toBe(120)
    expect(declaredMinWidthOf(col({ prop: 'a', minWidth: 'abc' }))).toBe(FIT_MIN_WIDTH)
  })
})

describe('artTable 单元格文本', () => {
  it('有 formatter 时走 formatter，否则 null / undefined 显示空、其余转字符串', () => {
    const row = { amount: 12.5, memo: null as string | null }

    expect(
      cellTextOf(
        col({
          prop: 'amount',
          formatter: (_row, _column, value) => `¥${String(value)}`,
        }),
        row,
        0,
      ),
    ).toBe('¥12.5')

    expect(cellTextOf(col({ prop: 'memo' }), row, 0)).toBe('')
    expect(cellTextOf(col({ prop: 'amount' }), row, 0)).toBe('12.5')
  })
})
