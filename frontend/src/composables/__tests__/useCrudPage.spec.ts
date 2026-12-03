import { describe, expect, it, vi } from 'vitest'
import { effectScope } from 'vue'
import { useCrudPage } from '../useCrudPage'

/** 页面配置 / 权限 store 不是本用例的对象，直接给固定值 */
vi.mock('@/stores/app', () => ({
  useAppStore: () => ({ pageSize: 15 }),
}))

vi.mock('@/stores/user', () => ({
  useUserStore: () => ({ hasAuth: (node: string | string[]) => node !== 'denied' }),
}))

vi.mock('@/utils/confirm', () => ({
  confirmDanger: vi.fn(async () => true),
}))

/** 筛选方案的持久化 key 需要路由；本用例不测持久化，给个固定 path 即可 */
vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/test/crud-page' }),
}))

vi.mock('element-plus', () => ({
  ElMessage: { success: vi.fn(), warning: vi.fn(), error: vi.fn() },
}))

interface Row {
  id: number
  name: string
}

function setup(extra: Record<string, unknown> = {}) {
  const listApi = vi.fn(async () => ({ list: [{ id: 1, name: 'A' }], total: 1 }))
  const remove = vi.fn(async () => null)
  const batchRemove = vi.fn(async () => null)

  const scope = effectScope()
  const api = scope.run(() =>
    useCrudPage<Row, { name: string }>({
      table: { api: listApi, initialQuery: { name: '' }, immediate: false },
      remove,
      batchRemove,
      removeTitle: '确认',
      ...extra,
    }),
  )!

  return { ...api, listApi, remove, batchRemove, stop: () => scope.stop() }
}

describe('useCrudPage', () => {
  it('无表单配置时不报错，submitForm 返回 false（整页手写覆盖的口子）', async () => {
    const page = setup()
    expect(() => page.openCreate()).not.toThrow()
    await expect(page.submitForm()).resolves.toBe(false)
    expect(page.isEdit.value).toBe(false)
    page.stop()
  })

  it('单条删除：确认 → 调接口 → 刷新列表', async () => {
    const page = setup()
    const ok = await page.removeOne({ id: 7, name: 'x' })

    expect(ok).toBe(true)
    expect(page.remove).toHaveBeenCalledWith(7)
    // immediate=false 时唯一一次 load 来自删除后的刷新
    expect(page.listApi).toHaveBeenCalledTimes(1)
    page.stop()
  })

  it('取消确认时不调删除接口，也不刷新', async () => {
    const { confirmDanger } = await import('@/utils/confirm')
    vi.mocked(confirmDanger).mockResolvedValueOnce(false)

    const page = setup()
    const ok = await page.removeOne({ id: 8, name: 'y' })

    expect(ok).toBe(false)
    expect(page.remove).not.toHaveBeenCalled()
    expect(page.listApi).not.toHaveBeenCalled()
    page.stop()
  })

  it('批量删除：用当前选中行的 id 调用 batchRemove', async () => {
    const page = setup()
    page.selection.value = [
      { id: 3, name: 'a' },
      { id: 4, name: 'b' },
    ]

    const ok = await page.removeSelected()

    expect(ok).toBe(true)
    expect(page.batchRemove).toHaveBeenCalledWith([3, 4])
    page.stop()
  })

  it('未配置 batchRemove 时批量删除直接返回 false', async () => {
    const scope = effectScope()
    const page = scope.run(() =>
      useCrudPage<Row, { name: string }>({
        table: { api: async () => ({ list: [], total: 0 }), initialQuery: { name: '' }, immediate: false },
      }),
    )!

    page.selection.value = [{ id: 1, name: 'a' }]
    await expect(page.removeSelected()).resolves.toBe(false)
    await expect(page.removeOne({ id: 1, name: 'a' })).resolves.toBe(false)
    scope.stop()
  })

  it('can() 与模板里的 v-auth 同一份口径', () => {
    const page = setup()
    expect(page.can('cccms:post:save')).toBe(true)
    expect(page.can('denied')).toBe(false)
    page.stop()
  })
})
