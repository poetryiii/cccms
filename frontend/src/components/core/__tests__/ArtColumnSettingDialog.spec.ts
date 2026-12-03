import { defineComponent, h, type Component } from 'vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ArtColumnSettingDialog from '../ArtColumnSettingDialog.vue'
import { i18n } from '@/locales'
import type { ArtTableColumn } from '@/types/table'

/**
 * 列设置弹窗是**纯展示层**：不持有状态、不做持久化，所有改动以事件抛回 `ArtTable`。
 * 所以这里把 Element Plus 的 `el-dialog` / `el-checkbox` / `el-button` 全部换成极简替身
 * （真身会 teleport 到 body，且勾选框的内部状态由 EP 自己管，测起来是测 EP 而不是测本组件），
 * 只断言「传入的草稿值 → 渲染结果」和「用户操作 → 事件载荷」这两条契约。
 */
const ElDialogStub = defineComponent({
  name: 'ElDialog',
  props: { modelValue: { type: Boolean, default: false } },
  emits: ['update:modelValue'],
  setup:
    (_, { slots }) =>
    () =>
      h('div', { class: 'dialog-stub' }, [slots.default?.(), slots.footer?.()]),
})

const ElCheckboxStub = defineComponent({
  name: 'ElCheckbox',
  props: {
    modelValue: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    title: { type: String, default: '' },
  },
  emits: ['change'],
  setup:
    (props, { emit }) =>
    () =>
      h('input', {
        type: 'checkbox',
        class: 'checkbox-stub',
        checked: props.modelValue,
        disabled: props.disabled,
        title: props.title,
        onChange: (event: Event) => emit('change', (event.target as HTMLInputElement).checked),
      }),
})

const ElButtonStub = defineComponent({
  name: 'ElButton',
  emits: ['click'],
  setup:
    (_, { slots, emit }) =>
    () =>
      h('button', { class: 'btn-stub', onClick: () => emit('click') }, slots.default?.()),
})

const ElIconStub = defineComponent({
  name: 'ElIcon',
  setup:
    (_, { slots }) =>
    () =>
      // 类名刻意不叫 `icon-stub`：`icon-xxx` 会被 icons:report 当成菜单图标别名扫出来
      h('span', { class: 'stub-icon' }, slots.default?.()),
})

const stubs: Record<string, Component> = {
  ElDialog: ElDialogStub,
  ElCheckbox: ElCheckboxStub,
  ElButton: ElButtonStub,
  ElIcon: ElIconStub,
}

/** `sortable: 'custom'` 才有排序勾选框；`lockVisible` 的行不可拖、不可藏 */
const columns: ArtTableColumn[] = [
  { prop: 'name', label: '名称', sortable: 'custom' },
  { prop: 'email', label: '邮箱' },
  { prop: 'action', label: '操作', lockVisible: true },
  { prop: 'amount', label: '金额', sortable: 'custom' },
]

function mountDialog(overrides: Record<string, unknown> = {}) {
  return mount(ArtColumnSettingDialog, {
    props: {
      modelValue: true,
      columns,
      hidden: [],
      sortDisabled: [],
      privacy: [],
      summaryHidden: [],
      summaryEnabled: true,
      summaryCount: 2,
      draggingProp: '',
      dragOverProp: '',
      resetWidthsPending: false,
      ...overrides,
    },
    global: { plugins: [i18n], stubs },
  })
}

type Wrapper = ReturnType<typeof mountDialog>

/** 数据行（跳过表头那一行） */
function bodyRows(wrapper: Wrapper) {
  return wrapper.findAll('.art-column-row:not(.art-column-row--head)')
}

/** 某行第 n 个勾选框：0 展示列 / 1 排序 / 2 隐私 / 3 汇总 */
function checkboxAt(wrapper: Wrapper, rowIndex: number, cellIndex: number) {
  return bodyRows(wrapper)[rowIndex].findAll('.art-column-cell')[cellIndex].find('input')
}

async function toggle(wrapper: Wrapper, rowIndex: number, cellIndex: number, checked: boolean) {
  const input = checkboxAt(wrapper, rowIndex, cellIndex)
  ;(input.element as HTMLInputElement).checked = checked
  await input.trigger('change')
}

describe('ArtColumnSettingDialog 列设置弹窗', () => {
  it('按 columns 渲染数据行，表头显示 已勾选/总数', () => {
    const wrapper = mountDialog({ columns, summaryCount: 2 })

    expect(bodyRows(wrapper)).toHaveLength(4)
    expect(wrapper.find('.art-column-row--head').text()).toContain('2/4')
    expect(bodyRows(wrapper).map((row) => row.find('.art-column-name').text())).toEqual([
      '名称',
      '邮箱',
      '操作',
      '金额',
    ])
  })

  it('展示列勾选框跟随 hidden，锁定列禁用', () => {
    const wrapper = mountDialog({ hidden: ['email'] })

    expect((checkboxAt(wrapper, 0, 0).element as HTMLInputElement).checked).toBe(true)
    expect((checkboxAt(wrapper, 1, 0).element as HTMLInputElement).checked).toBe(false)
    expect((checkboxAt(wrapper, 2, 0).element as HTMLInputElement).disabled).toBe(true)
  })

  it('排序勾选框只对 sortable="custom" 的列可用，且跟随 sortDisabled', () => {
    const wrapper = mountDialog({ sortDisabled: ['name'] })

    expect((checkboxAt(wrapper, 0, 1).element as HTMLInputElement).disabled).toBe(false)
    expect((checkboxAt(wrapper, 0, 1).element as HTMLInputElement).checked).toBe(false)
    // email 没有声明服务端排序能力 → 禁用且不勾
    expect((checkboxAt(wrapper, 1, 1).element as HTMLInputElement).disabled).toBe(true)
    expect((checkboxAt(wrapper, 3, 1).element as HTMLInputElement).checked).toBe(true)
  })

  it('隐私勾选框跟随 privacy，锁定列禁用', () => {
    const wrapper = mountDialog({ privacy: ['amount'] })

    expect((checkboxAt(wrapper, 3, 2).element as HTMLInputElement).checked).toBe(true)
    expect((checkboxAt(wrapper, 0, 2).element as HTMLInputElement).checked).toBe(false)
    expect((checkboxAt(wrapper, 2, 2).element as HTMLInputElement).disabled).toBe(true)
  })

  it('未开启汇总行时汇总列整列禁用，summaryHidden 命中则不勾', () => {
    const disabled = mountDialog({ summaryEnabled: false })
    expect(
      bodyRows(disabled).every((_, index) => (checkboxAt(disabled, index, 3).element as HTMLInputElement).disabled),
    ).toBe(true)

    const partial = mountDialog({ summaryHidden: ['name'] })
    expect((checkboxAt(partial, 0, 3).element as HTMLInputElement).checked).toBe(false)
    expect((checkboxAt(partial, 1, 3).element as HTMLInputElement).checked).toBe(true)
  })

  it('表头「清空」在无可清列时禁用，可点时抛 clear-all-summary', async () => {
    const empty = mountDialog({ summaryCount: 0 })
    expect(empty.find('.art-column-clear-all').attributes('disabled')).toBeDefined()

    const wrapper = mountDialog({ summaryCount: 2 })
    await wrapper.find('.art-column-clear-all').trigger('click')
    expect(wrapper.emitted('clear-all-summary')).toHaveLength(1)
  })

  it('行尾清空按钮：未开汇总或该列已取消汇总时禁用，可点时抛 clear-summary(prop)', async () => {
    const disabled = mountDialog({ summaryHidden: ['name'] })
    expect(disabled.findAll('.art-column-clear')[0].attributes('disabled')).toBeDefined()

    const wrapper = mountDialog()
    await wrapper.findAll('.art-column-clear')[3].trigger('click')
    expect(wrapper.emitted('clear-summary')).toEqual([['amount']])
  })

  it('四个勾选框的变化以 (prop, 布尔) 抛回', async () => {
    const wrapper = mountDialog()

    await toggle(wrapper, 1, 0, false)
    await toggle(wrapper, 0, 1, false)
    await toggle(wrapper, 0, 2, true)
    await toggle(wrapper, 1, 3, false)

    expect(wrapper.emitted('toggle-visible')).toEqual([['email', false]])
    expect(wrapper.emitted('toggle-sort')).toEqual([['name', false]])
    expect(wrapper.emitted('toggle-privacy')).toEqual([['name', true]])
    expect(wrapper.emitted('toggle-summary')).toEqual([['email', false]])
  })

  it('确定 / 取消 / 三个重置各自抛事件，重置列宽待生效时提示常显', async () => {
    const wrapper = mountDialog({ resetWidthsPending: true })
    expect(wrapper.find('.art-column-reset-hint').exists()).toBe(true)

    const buttons = wrapper.findAll('.art-column-footer .btn-stub')
    // 顺序：重置列宽 / 重置列 / 全部重置 / 取消 / 确定
    await buttons[0].trigger('click')
    await buttons[1].trigger('click')
    await buttons[2].trigger('click')
    await buttons[3].trigger('click')
    await buttons[4].trigger('click')

    expect(wrapper.emitted('reset-widths')).toHaveLength(1)
    expect(wrapper.emitted('reset-columns')).toHaveLength(1)
    expect(wrapper.emitted('reset-all')).toHaveLength(1)
    expect(wrapper.emitted('update:modelValue')).toEqual([[false]])
    expect(wrapper.emitted('confirm')).toHaveLength(1)
  })

  it('拖拽：状态类与 draggable 跟随入参，事件带回列对象', async () => {
    const wrapper = mountDialog({ draggingProp: 'email', dragOverProp: 'amount' })
    const rows = bodyRows(wrapper)

    expect(rows[1].classes()).toContain('is-dragging')
    expect(rows[3].classes()).toContain('is-drop-target')
    expect(rows[2].attributes('draggable')).toBe('false')
    expect(rows[0].attributes('draggable')).toBe('true')

    await rows[0].trigger('dragstart')
    await rows[0].trigger('dragover')
    await rows[0].trigger('drop')
    await rows[0].trigger('dragend')

    expect(wrapper.emitted('drag-start')?.[0][0]).toMatchObject({ prop: 'name' })
    expect(wrapper.emitted('drag-over')?.[0][0]).toMatchObject({ prop: 'name' })
    expect(wrapper.emitted('drop')?.[0][0]).toMatchObject({ prop: 'name' })
    expect(wrapper.emitted('drag-end')).toHaveLength(1)
  })

  /*
   * 触摸拖拽：手机上没有 HTML5 拖放，靠手柄上的 pointer 事件上报
   * 「开始 → 划过哪一行 → 松手」。jsdom 没实现 PointerEvent，这里直接构造
   * 事件对象并补上指针字段（组件只读 pointerType / pointerId / clientX / clientY）。
   */
  function pointerEvent(type: string, init: { pointerType?: string; pointerId?: number; x?: number; y?: number }) {
    const event = new Event(type, { bubbles: true })
    return Object.assign(event, {
      pointerType: init.pointerType ?? 'touch',
      pointerId: init.pointerId ?? 1,
      clientX: init.x ?? 0,
      clientY: init.y ?? 0,
    }) as unknown as PointerEvent
  }

  it('触摸拖拽：手柄按下 / 划过其他行 / 松手各自抛事件，鼠标交给原生拖放', async () => {
    const wrapper = mountDialog()
    const rows = bodyRows(wrapper)
    const handle = rows[0].find('.art-column-drag')

    // 鼠标不接管：桌面端继续用 HTML5 拖放
    handle.element.dispatchEvent(pointerEvent('pointerdown', { pointerType: 'mouse' }))
    expect(wrapper.emitted('touch-drag-start')).toBeUndefined()

    handle.element.dispatchEvent(pointerEvent('pointerdown', { pointerId: 7 }))
    expect(wrapper.emitted('touch-drag-start')).toEqual([['name']])

    // 手指“压”在第三行（amount）上：命中哪一行由 elementFromPoint 决定
    const original = document.elementFromPoint
    document.elementFromPoint = () => rows[3].element
    handle.element.dispatchEvent(pointerEvent('pointermove', { pointerId: 7, y: 120 }))
    handle.element.dispatchEvent(pointerEvent('pointermove', { pointerId: 7, y: 120 }))
    document.elementFromPoint = original
    // 同一行里连续移动只上报一次
    expect(wrapper.emitted('touch-drag-over')).toEqual([['amount']])

    handle.element.dispatchEvent(pointerEvent('pointerup', { pointerId: 7 }))
    expect(wrapper.emitted('touch-drag-end')).toEqual([[true]])
  })

  it('触摸拖拽：手势被系统打断时上报 commit=false', () => {
    const wrapper = mountDialog()
    const handle = bodyRows(wrapper)[1].find('.art-column-drag')

    handle.element.dispatchEvent(pointerEvent('pointerdown', { pointerId: 3 }))
    handle.element.dispatchEvent(pointerEvent('pointercancel', { pointerId: 3 }))

    expect(wrapper.emitted('touch-drag-start')).toEqual([['email']])
    expect(wrapper.emitted('touch-drag-end')).toEqual([[false]])
  })
})
