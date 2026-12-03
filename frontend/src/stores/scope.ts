import { useExportTaskStore } from './exportTask'
import { useMenuStore } from './menu'
import { useNoticeStore } from './notice'
import { useUserStore } from './user'
import { useWorktabStore } from './worktab'

/**
 * 账号级 store 清理表（登出 / 换账号 / 401 强制登出共用）。
 *
 * ## 为什么用表而不是逐行调用
 *
 * 以前 `resetAfterLogout()` 里手写 6 行 `useXxxStore().reset()`：新增一个带账号数据的
 * store 时忘加一行，就会把上一个账号的数据带进下一次会话（角标、导出任务、菜单缓存
 * 都是这么残留过的）。改成「表驱动」后，只有**显式登记**的 store 会被清理，
 * 新增 store 的人必须在本文件加一行 —— 漏登记的代价从「静默残留」变成「测试直接报错」
 * （见 `__tests__/scope.spec.ts` 的完整性断言）。
 *
 * ## 哪些 store 不在这里
 *
 * - `useAppStore()`：系统名称 / Logo / 水印来自公开接口 `GET /config/ui`，与账号无关，
 *   换账号后必须继续用同一份（清掉会让界面闪回兜底品牌）。
 * - `useSettingStore()`：主题是**本机偏好**（localStorage 里的用户选择），
 *   登出不该把用户调好的外观重置掉。
 */
interface AccountScopedStore {
  /** 诊断用的可读名字（报错 / 断言里出现） */
  name: string
  /** 取 store 实例；必须带 `reset()` */
  use: () => { reset: () => void }
}

/**
 * 清理顺序有意义：先断账号身份（user），再清依赖它的缓存（menu 的收藏 key 依赖
 * `user.profile.id`），最后清纯内存的 UI 态。
 */
const ACCOUNT_SCOPED: readonly AccountScopedStore[] = [
  { name: 'user', use: useUserStore },
  { name: 'menu', use: useMenuStore },
  { name: 'notice', use: useNoticeStore },
  { name: 'exportTask', use: useExportTaskStore },
  { name: 'worktab', use: useWorktabStore },
]

/** 已登记的账号级 store 名字（供测试断言「新增 store 有没有登记」） */
export const ACCOUNT_SCOPED_NAMES: readonly string[] = ACCOUNT_SCOPED.map((item) => item.name)

/**
 * 遍历清理全部账号级 store。
 *
 * 必须在 Pinia 已激活（`setActivePinia` / app 挂载之后）调用；`resetAfterLogout()`
 * 只在运行时（401 拦截器、登出按钮、踢下线事件）触发，天然满足。
 */
export function resetAllStores(): void {
  for (const entry of ACCOUNT_SCOPED) {
    entry.use().reset()
  }
}
