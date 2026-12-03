/**
 * 危险操作的二次确认（删除 / 强制下线 / 覆盖导出…）。
 *
 * 统一解决三件事，避免各页面各写一遍 try/catch：
 *   1. 用户点「取消」在 Element Plus 里是 **reject**，不吞掉会变成未捕获的 Promise；
 *   2. 默认 `type: 'warning'`，危险操作一律黄色图标，视觉口径一致；
 *   3. 返回布尔值，调用点写成 `if (!(await confirmDanger(...))) return`，比
 *      「try { await confirm } catch { return }」更难写错。
 */

import { ElMessageBox } from 'element-plus'

type MessageBoxOptions = NonNullable<Parameters<typeof ElMessageBox.confirm>[2]>

/**
 * @param message 正文（可含已翻译的插值）
 * @param title   标题
 * @param options 覆盖默认项（自定义按钮文案、`autofocus: false` 等）
 * @return 确认 = true；取消 / 关闭 = false（不会抛异常）
 */
export async function confirmDanger(message: string, title: string, options: MessageBoxOptions = {}): Promise<boolean> {
  try {
    await ElMessageBox.confirm(message, title, { type: 'warning', ...options })

    return true
  } catch {
    return false
  }
}
