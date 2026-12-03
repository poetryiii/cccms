import { computed, ref } from 'vue'
import { describe, expect, it } from 'vitest'
import { useColumnSettings } from '@/composables/useColumnSettings'
import type { ArtTableColumn } from '@/types/table'

/**
 * 这里只覆盖「列设置的草稿排序」这一块（含手机端的触摸拖拽），
 * 显隐 / 汇总 / 隐私的读写规则由 ArtColumnSettingDialog 的渲染契约间接兜住。
 */
const baseColumns: ArtTableColumn[] = [
  { prop: 'id', label: 'ID' },
  { prop: 'name', label: '名称' },
  { prop: 'amount', label: '金额' },
  // 锁定列（操作列）永远排在最后、不可拖
  { prop: 'action', label: '操作', slot: 'action', lockVisible: true },
]

let storageSeq = 0

function create(columns: ArtTableColumn[] = baseColumns) {
  const cols = ref(columns)
  // 每个实例一个独立的 storageId：localStorage 在同一个 jsdom 里是共享的，不隔离会串数据
  const storageId = `unit-test-column-settings-${(storageSeq += 1)}`
  const api = useColumnSettings({
    columns: computed(() => cols.value),
    storageId: () => storageId,
    defaultHidden: () => [],
    defaultSort: () => undefined,
    sort: () => null,
    resetWidths: () => undefined,
  })

  return { api, cols }
}

describe('useColumnSettings 草稿排序', () => {
  it('触摸拖拽：松手时把拖拽列插到落点位置，锁定列仍在末尾', () => {
    const { api } = create()
    api.openColumnDialog()

    api.onColumnTouchStart('amount')
    expect(api.draggingProp.value).toBe('amount')

    api.onColumnTouchOver('id')
    expect(api.dragOverProp.value).toBe('id')
    // 划过只是画落点高亮，顺序要等松手才变
    expect(api.dialogColumns.value.map((col) => col.prop)).toEqual(['id', 'name', 'amount', 'action'])

    api.onColumnTouchEnd(true)
    expect(api.dialogColumns.value.map((col) => col.prop)).toEqual(['amount', 'id', 'name', 'action'])
    expect(api.draggingProp.value).toBe('')
    expect(api.dragOverProp.value).toBe('')
  })

  it('触摸拖拽：手势被系统打断（commit=false）不换位，只清状态', () => {
    const { api } = create()
    api.openColumnDialog()

    api.onColumnTouchStart('name')
    api.onColumnTouchOver('amount')
    api.onColumnTouchEnd(false)

    expect(api.dialogColumns.value.map((col) => col.prop)).toEqual(['id', 'name', 'amount', 'action'])
    expect(api.draggingProp.value).toBe('')
  })

  it('触摸拖拽：锁定列不能作为拖拽起点，也不能作为落点', () => {
    const { api } = create()
    api.openColumnDialog()

    api.onColumnTouchStart('action')
    expect(api.draggingProp.value).toBe('')

    api.onColumnTouchStart('name')
    api.onColumnTouchOver('action')
    expect(api.dragOverProp.value).toBe('')
  })

  it('触摸拖拽与原生拖放共用同一套换位规则', () => {
    const { api } = create()
    api.openColumnDialog()

    // 原生拖放：拖起 name、落在 id 上
    api.onColumnDragStart(baseColumns[1], { preventDefault: () => undefined } as unknown as DragEvent)
    api.onColumnDrop(baseColumns[0], { preventDefault: () => undefined } as unknown as DragEvent)

    expect(api.dialogColumns.value.map((col) => col.prop)).toEqual(['name', 'id', 'amount', 'action'])
  })

  it('左侧固定的锁定列始终在第一列（横向滚动时钉在最左），操作列仍在末尾', () => {
    // 对应业务页账户层的「锁定」列：fixed: 'left' + lockVisible
    const fixedLeft: ArtTableColumn[] = [
      { prop: 'name', label: '名称' },
      { prop: 'locked_column', label: '锁定列', slot: 'locked_column', lockVisible: true, fixed: 'left' },
      { prop: 'cost', label: '消耗' },
      { prop: 'action', label: '操作', slot: 'action', lockVisible: true, fixed: 'right' },
    ]
    const { api } = create(fixedLeft)

    // 声明在中间也要归位到首列
    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['locked_column', 'name', 'cost', 'action'])

    // 用户拖拽 / 确定后仍不能把它挤走
    api.openColumnDialog()
    api.onColumnTouchStart('cost')
    api.onColumnTouchOver('name')
    api.onColumnTouchEnd(true)
    api.applyColumnSetting()

    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['locked_column', 'cost', 'name', 'action'])
  })

  it('固定右侧的列（页面漏写 lockVisible）不可拖动、不接受落点', () => {
    // 业务页的操作列一度漏了 lockVisible：`fixed: 'right'` 却能被拖走 / 被别的列压在后面
    const fixedRight: ArtTableColumn[] = [
      { prop: 'name', label: '名称' },
      { prop: 'cost', label: '消耗' },
      { prop: 'action', label: '操作', slot: 'action', fixed: 'right' },
    ]
    const event = { preventDefault: () => undefined } as unknown as DragEvent
    const { api } = create(fixedRight)
    api.openColumnDialog()

    // 拖着别的列落在它上面：不接（否则会插到固定列之后，固定层会盖住后面的列）
    api.onColumnDragStart(fixedRight[1], event)
    api.onColumnDragOver(fixedRight[2], event)
    expect(api.dragOverProp.value).toBe('')
    api.onColumnDrop(fixedRight[2], event)
    expect(api.dialogColumns.value.map((col) => col.prop)).toEqual(['name', 'cost', 'action'])
    api.onColumnDragEnd()

    // 它自己也不可拖
    api.onColumnDragStart(fixedRight[2], event)
    expect(api.draggingProp.value).toBe('')
  })

  it('顺序记录里固定右列不在末尾时自动归位（不需要手动重置）', () => {
    const columns: ArtTableColumn[] = [
      { prop: 'name', label: '名称' },
      { prop: 'cost', label: '消耗' },
      { prop: 'click', label: '点击' },
      { prop: 'action', label: '操作', slot: 'action', fixed: 'right' },
    ]
    const { api } = create(columns)

    // 历史脏记录：click 被写在了固定右列后面
    api.columnOrder.value = ['name', 'cost', 'action', 'click']
    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['name', 'cost', 'click', 'action'])
  })
})

describe('useColumnSettings 顺序记录与列集合变化', () => {
  /** 同一个 storageId 下挂两套列（对应 /demo/consume 的账户层与项目层） */
  const accountColumns: ArtTableColumn[] = [
    { prop: 'account_name', label: '账户' },
    { prop: 'cost', label: '消耗' },
    { prop: 'click', label: '点击' },
    { prop: 'action', label: '操作', slot: 'action', lockVisible: true },
  ]
  const projectColumns: ArtTableColumn[] = [
    { prop: 'project_name', label: '项目' },
    { prop: 'cost', label: '消耗' },
    { prop: 'click', label: '点击' },
    { prop: 'action', label: '操作', slot: 'action', lockVisible: true },
  ]

  it('共用顺序记录时，记录里没有的列留在原位（不再被甩到末尾）', () => {
    const { api, cols } = create(accountColumns)

    // 在账户层拖一次并「确定」，把顺序写进本地记录
    api.openColumnDialog()
    api.onColumnTouchStart('cost')
    api.onColumnTouchOver('account_name')
    api.onColumnTouchEnd(true)
    api.applyColumnSetting()
    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['cost', 'account_name', 'click', 'action'])

    // 切到项目层：项目名不在记录里，但它声明在第一列，就该留在第一列
    cols.value = projectColumns
    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['project_name', 'cost', 'click', 'action'])
  })

  it('页面新增的列出现在它声明的位置，而不是末尾', () => {
    const { api, cols } = create(accountColumns)

    api.openColumnDialog()
    api.applyColumnSetting()
    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['account_name', 'cost', 'click', 'action'])

    // 在 cost 与 click 之间新增一列：记录的顺序里没有它，仍应插在两列中间
    cols.value = [
      accountColumns[0],
      accountColumns[1],
      { prop: 'cvr', label: '转化率' },
      accountColumns[2],
      accountColumns[3],
    ]
    expect(api.visibleColumns.value.map((col) => col.prop)).toEqual(['account_name', 'cost', 'cvr', 'click', 'action'])
  })
})
