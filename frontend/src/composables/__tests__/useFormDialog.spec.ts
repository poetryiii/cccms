import { describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import type { FormInstance } from 'element-plus'
import { useFormDialog } from '../useFormDialog'

interface Row {
  id: number
  name: string
  status: number
}

function setup(options: Partial<Parameters<typeof useFormDialog<Row>>[0]> = {}) {
  const submit = vi.fn().mockResolvedValue(undefined)
  const scope = effectScope()
  const api = scope.run(() =>
    useFormDialog<Row>({
      empty: () => ({ id: 0, name: '', status: 1 }),
      submit,
      ...options,
    }),
  )!

  return { ...api, submit, stop: () => scope.stop() }
}

describe('useFormDialog', () => {
  it('openCreate 重置表单并带上预置值', () => {
    const { form, openCreate, visible, isEdit } = setup()
    form.name = '残留'
    openCreate({ status: 0 })

    expect(visible.value).toBe(true)
    expect(isEdit.value).toBe(false)
    expect(form.name).toBe('')
    expect(form.status).toBe(0)
  })

  it('openEdit 只回填空表单声明过的字段（服务端多余字段不污染表单）', async () => {
    const { form, openEdit } = setup()
    await openEdit({ id: 9, name: '经理', status: 1, children: [{}], inherited: ['x'] } as Partial<Row>)

    expect(form.id).toBe(9)
    expect(form.name).toBe('经理')
    expect('children' in form).toBe(false)
    expect('inherited' in form).toBe(false)
  })

  it('传入 id 时先拉详情再开窗，并在 afterOpen 之后才认为已打开', async () => {
    const order: string[] = []
    const read = vi.fn().mockImplementation(async (id: number) => {
      order.push(`read:${id}`)
      return { id, name: '详情名', status: 0 }
    })
    const { form, visible, openEdit } = setup({
      read,
      afterOpen: () => {
        order.push(`after:${visible.value}`)
      },
    })

    await openEdit(7)

    expect(read).toHaveBeenCalledWith(7)
    expect(form.name).toBe('详情名')
    expect(order).toEqual(['read:7', 'after:true'])
  })

  it('校验不通过时不提交', async () => {
    const formRef = ref<FormInstance>({
      validate: () => Promise.reject(new Error('invalid')),
    } as unknown as FormInstance)
    const { submitForm, submit, openCreate } = setup({ formRef })
    openCreate()

    await expect(submitForm()).resolves.toBe(false)
    expect(submit).not.toHaveBeenCalled()
  })

  it('beforeSubmit 返回字符串时按 warning 中断，且不提交', async () => {
    const { submitForm, submit, openCreate } = setup({ beforeSubmit: () => '请选择状态' })
    openCreate()

    await expect(submitForm()).resolves.toBe(false)
    expect(submit).not.toHaveBeenCalled()
  })

  it('提交成功后关闭弹窗并回调 onSuccess', async () => {
    const onSuccess = vi.fn()
    const { submitForm, submit, visible, openCreate } = setup({ onSuccess })
    openCreate({ name: '新角色' })
    await nextTick()

    await expect(submitForm()).resolves.toBe(true)
    expect(submit).toHaveBeenCalledWith({ id: 0, name: '新角色', status: 1 }, false)
    expect(visible.value).toBe(false)
    expect(onSuccess).toHaveBeenCalledTimes(1)
  })
})
