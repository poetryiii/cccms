/**
 * 全局消息提示的两个补充能力（`ElMessage` 本身已覆盖 90% 场景，不重复包一层）。
 *
 * 1. **常驻 loading**：`ElMessage` 没有「手动关闭」的语义糖，得自己记住 `duration: 0`
 *    返回的那个实例再 `close()`。下载备份、导出、批量上传这类几秒到几十秒的操作，
 *    只要一处忘了 close，就会留下一条永远不消失的提示，用户以为系统卡死。
 * 2. **同 key 去重**：批量操作（一次点 20 行、连点 5 次下载）会刷出一串一模一样的
 *    toast 把屏幕盖住。同 key 的提示只保留最新一条，旧的自然消失。
 *
 * 刻意**不**封装 `ElMessage.success()` 这类一次性提示：它本身已经够短，
 * 包一层只会让调用点多绕一圈，还丢掉 `message` 可以是纯字符串这个便利。
 */

import { ElMessage } from 'element-plus'

/** `ElMessage` 返回的消息句柄（内部就是 `{ close }` + 组件实例） */
type MessageInstance = ReturnType<typeof ElMessage>

type MessageType = 'success' | 'warning' | 'info' | 'error'

/** 同 key 只留一条 */
const holders = new Map<string, MessageInstance>()

/**
 * 用同 key 替换旧提示。
 *
 * `onClose` 里要比一次「当前这条是不是我」：旧实例的 close 是异步触发的，
 * 可能晚于新实例创建，不比就会出现「新提示刚出来，key 却被旧提示的回调删掉」。
 */
function replace(key: string, text: string, type: MessageType, persistent: boolean): MessageInstance {
  holders.get(key)?.close()

  // `onClose` 里引用了 `instance` 自身：回调是关闭时才触发的，那时 const 早已初始化
  const instance: MessageInstance = ElMessage({
    message: text,
    type,
    duration: persistent ? 0 : 3000,
    showClose: persistent,
    onClose: () => {
      if (holders.get(key) === instance) {
        holders.delete(key)
      }
    },
  })
  holders.set(key, instance)

  return instance
}

/**
 * 常驻 loading 提示（需手动关闭）。
 *
 * @param text 提示文案（已翻译）
 * @param key  去重键：同 key 的旧提示会被替换。默认 `global`，同一时刻只允许一条全局 loading
 * @return 消息句柄，一般不用管 —— 用 {@link closeLoading} 关闭更省事
 */
export function loadingMessage(text: string, key = 'global'): MessageInstance {
  return replace(key, text, 'info', true)
}

/**
 * 关闭常驻 loading。
 *
 * @param key 与 {@link loadingMessage} 一致的 key；不传则关全局那条
 */
export function closeLoading(key = 'global'): void {
  holders.get(key)?.close()
  holders.delete(key)
}

/**
 * 带 key 的一次性提示：同 key 只留一条（批量操作刷屏时用）。
 *
 * @param type 提示类型
 * @param text 提示文案（已翻译）
 * @param key  去重键，建议用「动作名 + 业务 id」，如 `download:12`
 */
export function notifyMessage(type: MessageType, text: string, key: string): MessageInstance {
  return replace(key, text, type, false)
}

/**
 * 包一层「请求前 loading、结束后必关」。
 *
 * 成功时把 loading 换成 success（`notifyMessage` 的 3 秒自动消失版），
 * 失败时**只关 loading、不吞异常** —— 错误提示由 `utils/request.ts` 的拦截器统一负责，
 * 这里再提示一遍就会出现两条重复报错。
 *
 * @param task    真正要跑的异步任务
 * @param text    loading 文案
 * @param options `key` 去重键；`success` 成功文案（不传则不提示）
 */
export async function withLoading<T>(
  task: () => Promise<T>,
  text: string,
  options: { key?: string; success?: string } = {},
): Promise<T> {
  const key = options.key ?? 'global'
  loadingMessage(text, key)
  try {
    const result = await task()
    if (options.success) {
      notifyMessage('success', options.success, key)
    } else {
      closeLoading(key)
    }

    return result
  } catch (error) {
    closeLoading(key)
    throw error
  }
}
