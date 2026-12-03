import { http } from './request'
import { getToken } from '@/utils/auth'

/**
 * 业务埋点上报（浏览器 → 后端 `POST /v1/track`）。
 *
 * ## 与 `clientError` 的分工
 *
 * `clientError` 只承载**异常**，写文件日志（`log` channel），面向排障；
 * 这里承载**行为**（菜单访问 / 关键按钮 / 异常率事件），写 `sys_track_event`，
 * 面向产品问题：「哪个菜单没人用、哪个按钮点下去就报错」。
 *
 * ## 四条约束（避免埋点自己变成故障源）
 *
 *  1. **批量**：2 秒窗口或满 20 条才发一次。逐条上报会让本接口变成全站最热的写请求。
 *  2. **可丢**：队列满了丢最旧的；请求失败不重试也不提示 —— 埋点是统计，不是业务。
 *  3. **仅登录态**：未登录（登录页）不上报，后端接口要求登录；登录页白屏走 `clientError`。
 *  4. **静默**：`__silent`，失败不弹全局提示。
 */
export interface TrackEvent {
  /** 事件名：`menu_view` / `button_click` / `client_error` / 自定义小写标识 */
  event: string
  /** 前端路由或接口路径 */
  path?: string
  /** 事件目标：菜单 path / 按钮标识 */
  target?: string
  /** 数值载荷（耗时 ms 等） */
  value?: number
  /** 1 正常 · 0 异常 */
  status?: number
  /** 附加信息（已截断，不要放敏感内容） */
  extra?: string
}

/** 一次 flush 的最大条数（与后端 `TrackEventInput::MAX_EVENTS` 对齐） */
const MAX_BATCH = 20

/** flush 窗口（毫秒）：足够合并一次页面跳转里的多条事件 */
const FLUSH_DELAY = 2000

/** 队列上限：超出的丢最旧，宁可丢统计也不能无限占内存 */
const MAX_QUEUE = 200

let queue: TrackEvent[] = []
let timer: number | null = null
let listening = false

/** 单个字段的保底截断：后端还会再截一次，这里避免把超长堆栈塞进队列 */
function clip(value: string, limit: number): string {
  return value.length > limit ? value.slice(0, limit) : value
}

function schedule(): void {
  if (timer !== null) {
    return
  }
  timer = window.setTimeout(() => {
    timer = null
    flushTrack()
  }, FLUSH_DELAY)
}

/** 页面即将隐藏时尽量把队列送出去（失败也无所谓，埋点可丢） */
function listenPageHide(): void {
  if (listening || typeof window === 'undefined') {
    return
  }
  listening = true
  window.addEventListener('pagehide', () => {
    if (queue.length > 0) {
      flushTrack()
    }
  })
}

/**
 * 入队一条事件。
 *
 * 未登录直接丢弃：后端要求登录，发出去只会换回一个 401 并触发一次无意义的清理流程。
 */
export function enqueueTrack(event: TrackEvent): void {
  try {
    if (!event.event || !getToken()) {
      return
    }

    queue.push({
      event: clip(event.event, 64),
      path: clip(event.path ?? '', 255),
      target: clip(event.target ?? '', 128),
      value: Number.isFinite(event.value) ? Math.trunc(event.value as number) : 0,
      status: event.status === 0 ? 0 : 1,
      extra: clip(event.extra ?? '', 512),
    })

    if (queue.length > MAX_QUEUE) {
      queue = queue.slice(queue.length - MAX_QUEUE)
    }

    listenPageHide()

    if (queue.length >= MAX_BATCH) {
      flushTrack()
    } else {
      schedule()
    }
  } catch {
    // 埋点链路上的任何异常都不能影响业务调用点
  }
}

/** 立即发送队列（测试与 `pagehide` 用；失败只丢事件） */
export function flushTrack(): void {
  if (timer !== null) {
    window.clearTimeout(timer)
    timer = null
  }

  while (queue.length > 0) {
    const batch = queue.splice(0, MAX_BATCH)
    void http.post('/track', { events: batch }, { __silent: true }).catch(() => {
      // 不重试：重试会在后端故障时放大流量
    })
  }
}

/** 清空本地队列（登出 / 测试用） */
export function resetTrack(): void {
  if (timer !== null) {
    window.clearTimeout(timer)
    timer = null
  }
  queue = []
}

/** 当前待发送条数（测试与调试用） */
export function pendingTrackCount(): number {
  return queue.length
}
