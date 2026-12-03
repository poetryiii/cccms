import { http } from './request'
import { enqueueTrack } from './track'

/**
 * 前端异常上报（浏览器 → 后端 `POST /v1/client-error`）。
 *
 * ## 为什么要有
 *
 * 后台是长期驻留系统：一个未捕获的渲染异常会让整块页面变空白，而服务端日志里
 * 只有一条正常的 200 —— 因为请求根本没发出去。没有这条通道，后端精心维护的
 * `trace_id` / `session_id` 在链路的第一跳就断了，运维只能拿到"打不开"。
 *
 * ## 三条约束（都是为了避免上报本身变成故障源）
 *
 *  1. **去重**：同一个 message + info 只报一次，并按 `MAX_REPORTS` 封顶。
 *     渲染循环里的异常会以每秒上百次的速度触发，不去重会把日志表打满。
 *  2. **静默**：走 `__silent`，失败不弹全局提示 —— 用户已经在看白屏了，
 *     再叠一条"服务器繁忙"只会让人更懵。
 *  3. **吞掉一切异常**：上报链路上的任何错误都不能抛回调用方（尤其是 errorHandler 内部）。
 */
export interface ClientErrorPayload {
  message: string
  stack?: string
  /** 出错阶段：`errorHandler` / `unhandledrejection` / 其它 */
  info?: string
  url?: string
  buildId?: string
}

/** 单次会话最多上报条数（刷新页面后重置：计数器在模块作用域内） */
const MAX_REPORTS = 20

/** 已上报过的错误指纹 */
const reported = new Set<string>()

export function reportClientError(payload: ClientErrorPayload): void {
  try {
    const message = String(payload.message ?? '').slice(0, 500)
    if (message === '') {
      return
    }

    const key = `${payload.info ?? ''}|${message}`
    if (reported.has(key) || reported.size >= MAX_REPORTS) {
      return
    }
    reported.add(key)

    // 同一份异常再进一次业务埋点（`client_error`）：统计侧要算「错误率」，
    // 而 `log` channel 是给人看的文本流，聚合不出比率。两条链路互不影响。
    enqueueTrack({
      event: 'client_error',
      path: String(payload.url ?? window.location.href).slice(0, 255),
      target: String(payload.info ?? '').slice(0, 128),
      status: 0,
      extra: message,
    })

    void http
      .post(
        '/client-error',
        {
          message,
          stack: String(payload.stack ?? '').slice(0, 4000),
          info: String(payload.info ?? '').slice(0, 120),
          url: (payload.url ?? window.location.href).slice(0, 500),
          buildId: payload.buildId ?? (typeof __BUILD_ID__ === 'string' ? __BUILD_ID__ : ''),
        },
        { __silent: true },
      )
      .catch(() => {
        // 上报失败不做任何事：重试会把故障放大
      })
  } catch {
    // 上报链路的同步异常同样吞掉
  }
}
