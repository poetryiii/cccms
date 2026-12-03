import { beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { HOME_PATH, useWorktabStore } from '../worktab'

/**
 * 只覆盖「会被 `useTable({ refreshOnActivated: 'stale' })` 依赖」的那部分行为。
 * 页签的增删改由 E2E 覆盖更划算（DOM 交互多、单测容易写成断言实现细节）。
 */
describe('worktab 数据过期标记', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('标记后只能消费一次', () => {
    const store = useWorktabStore()

    store.markStale('/cccms/user')
    expect(store.consumeStale('/cccms/user')).toBe(true)
    expect(store.consumeStale('/cccms/user')).toBe(false)
  })

  it('同一路径重复标记只记一条', () => {
    const store = useWorktabStore()

    store.markStale('/cccms/user')
    store.markStale('/cccms/user')

    expect(store.stalePaths).toHaveLength(1)
  })

  it('不同路径互不干扰', () => {
    const store = useWorktabStore()

    store.markStale('/cccms/user')
    store.markStale('/cccms/role')

    expect(store.consumeStale('/cccms/role')).toBe(true)
    expect(store.consumeStale('/cccms/user')).toBe(true)
  })

  it('未标记的路径不触发刷新', () => {
    const store = useWorktabStore()

    expect(store.consumeStale('/cccms/notice')).toBe(false)
  })

  it('reset（登出 / 换账号）会清掉残留标记', () => {
    const store = useWorktabStore()

    store.markStale('/cccms/user')
    store.reset()

    expect(store.stalePaths).toEqual([])
    expect(store.active).toBe(HOME_PATH)
  })
})
