import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { ACCOUNT_SCOPED_NAMES, resetAllStores } from '@/stores/scope'
import { useExportTaskStore } from '@/stores/exportTask'
import { useMenuStore } from '@/stores/menu'
import { useNoticeStore } from '@/stores/notice'
import { useUserStore } from '@/stores/user'
import { useWorktabStore } from '@/stores/worktab'
import { clearToken } from '@/utils/auth'

/**
 * 账号级 store 清理表。
 *
 * 守两件事：
 * 1. 登记表覆盖全部**存放账号数据**的 store —— 漏一个就会把上一账号的数据带进下一会话；
 * 2. `resetAllStores()` 真把每个 store 都清干净（不是只调用了一次空函数）。
 */
describe('stores/scope', () => {
  beforeEach(() => {
    clearToken()
    setActivePinia(createPinia())
  })

  it('登记表覆盖全部账号级 store', () => {
    expect([...ACCOUNT_SCOPED_NAMES].sort()).toEqual(['exportTask', 'menu', 'notice', 'user', 'worktab'])
  })

  it('resetAllStores 清空每个账号级 store 的状态', () => {
    const user = useUserStore()
    const menu = useMenuStore()
    const notice = useNoticeStore()
    const exportTask = useExportTaskStore()
    const worktab = useWorktabStore()

    user.token = 'stale-token'
    menu.menus = [{ id: 1, title: '旧账号菜单' } as never]
    notice.unread = 7
    exportTask.unfinished = 2
    worktab.addTab({ path: '/cccms/user', name: 'user', title: '用户管理' })

    resetAllStores()

    expect(user.token).toBe('')
    expect(user.profile).toBeNull()
    expect(menu.menus).toEqual([])
    expect(menu.loaded).toBe(false)
    expect(notice.unread).toBe(0)
    expect(exportTask.unfinished).toBe(0)
    expect(worktab.tabs.map((tab) => tab.path)).toEqual(['/dashboard'])
  })
})
