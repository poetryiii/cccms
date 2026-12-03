import { onUnmounted, readonly, ref } from 'vue'
import { realtimeTicket } from '@/api/auth'
import { useUserStore } from '@/stores/user'

/**
 * 实时推送（F9）：SSE / WebSocket 双通道客户端。
 *
 * ## 两种 driver 是等价的
 *
 * 服务端两条通道共用 `Realtime` 事件源，事件名与载荷一致（见 `process/Sse.php` 与
 * `process/Websocket.php`）。这里把两边都还原成 `{ id, event, data }` 再分发，
 * 所以订阅方（`useRealtime().on()`）完全不需要知道底层用的是哪种通道。
 *
 * 默认 `sse`（后台只需服务端下行）；需要客户端上行时构建期指定
 * `VITE_REALTIME_DRIVER=ws`。地址同样可覆盖：`VITE_SSE_URL` / `VITE_WS_URL`。
 *
 * ## 为什么不用浏览器的「自动重连」
 *
 * `EventSource` 自带重连，但它重连时**不会**带 `Last-Event-ID` 之外的任何控制：
 * 我们需要自己传 `last_id`（后端的补发窗口按事件 id 过滤），还要能在登出 / 被踢时
 * 彻底停掉。所以统一走「自己 close + 自己退避重连」。`WebSocket` 没有自动重连，
 * 这里复用同一套退避逻辑。
 *
 * ## 令牌怎么带
 *
 * 两种通道都不支持自定义请求头，令牌只能放 query（`?token=`）。为把泄露面压到最小，
 * 连接前先向 `/auth/realtime-ticket` 换一张 **120 秒、scope=realtime** 的票据：
 *   - 票据不能调 REST（`CheckLogin` 拒绝任何带 scope 的令牌），用途只有握手；
 *   - 过期即废，即使落到 access log / 历史记录里也几乎没有利用价值。
 * 取票失败（后端版本较旧 / 网络抖动）时回退到会话令牌，保证推送不因此断开。
 * 部署侧仍建议对推送地址关闭 access log（或只记 IP）。
 *
 * ## 连接是单例
 *
 * 整个后台只有一条连接：`connectRealtime()` 幂等，重复调用不会开第二条。
 * 每个标签页各自一条（浏览器不共享），这是长连接的正常形态。
 */

export type RealtimeEventName = 'notice' | 'job' | 'logout'

type Handler = (data: Record<string, unknown>) => void
type Transport = 'sse' | 'ws'

/** 只订阅这几个事件：服务端推别的事件名会被忽略（避免协议漂移；心跳 ping/pong 也在这里被丢掉） */
const EVENT_NAMES: RealtimeEventName[] = ['notice', 'job', 'logout']

const connected = ref(false)
const handlers = new Map<string, Set<Handler>>()

const transport: Transport = (() => {
  const configured = (import.meta.env.VITE_REALTIME_DRIVER as string | undefined) ?? ''

  return configured.toLowerCase() === 'ws' ? 'ws' : 'sse'
})()

let source: EventSource | null = null
let socket: WebSocket | null = null
let retryTimer: number | null = null
let retryDelay = 1000

/**
 * 已收到的最大事件 id，落在 `sessionStorage`：刷新页面（F5 / 硬跳转）后仍能接着补发。
 *
 * 用 sessionStorage 而不是 localStorage：一个标签页一条连接，跨标签页共享这个 id 会让
 * 另一个标签页「看起来收到过」它其实没收到的事件（补发窗口是按 `id > last_id` 过滤的）。
 * 读写都包 try/catch —— 隐私模式 / 被策略禁用时只是退回「只在内存里记」。
 */
const LAST_ID_KEY = 'cccms:realtime:last-id'

function readLastId(): number {
  try {
    return Math.max(0, Number(window.sessionStorage.getItem(LAST_ID_KEY)) || 0)
  } catch {
    return 0
  }
}

function clearLastId(): void {
  try {
    window.sessionStorage.removeItem(LAST_ID_KEY)
  } catch {
    // 忽略
  }
}

let lastEventId = readLastId()
/** 正在向服务端换实时票据（防并发重复取票 / 重复建连） */
let connecting = false
/** 连接代次：换票是异步的，期间可能已登出 —— 回来时对不上就丢弃这次结果 */
let connectEpoch = 0

/**
 * 实例号 → 端口。
 *
 * 规则与 `server/config/ports.php` 完全一致：HTTP = 8787 + 10 × (实例号 - 1)，
 * SSE = HTTP + 1，WS = HTTP + 2。
 *
 * 实例号由 `vite.config.ts` 在构建期注入（`__CCCMS_INSTANCE__`），只取前端自己的
 * `VITE_INSTANCE`（不读后端 `.env`：前端可能在别的机器上单独构建）。都没配时按实例 1，
 * 与单实例部署的旧行为一致。
 *
 * `typeof` 判断不能省：单测（vitest）不经过 Vite 的 define，直接取值会抛 ReferenceError。
 */
function instancePort(offset: number): number {
  const injected = typeof __CCCMS_INSTANCE__ === 'number' ? __CCCMS_INSTANCE__ : 1
  const instance = Number.isInteger(injected) && injected > 0 ? injected : 1

  return 8787 + 10 * (instance - 1) + offset
}

/**
 * SSE 地址。
 *
 * 生产用 `VITE_SSE_URL=/sse/stream` 走同域反代（见 `.env.production`）。
 *
 * 兜底分两种协议，**不能用 location.protocol 直接拼**：
 *   - http 页面：直连本实例的 SSE 端口（实例 1 是 8788；不能是 HTTP 端口，那是接口服务），
 *     本地 / 内网排查方便；
 *   - https 页面：退回同域 `/sse/stream`。SSE 端口是 workerman 的明文 TCP 服务、不做 TLS，
 *     https 页面对着它发 TLS 握手，服务端会把这段二进制当非法 HTTP 请求直接断开，
 *     浏览器只报 `net::ERR_CONNECTION_CLOSED` —— 端口明明是通的，却像"推送进程没起"，
 *     线上排查代价极高（这个默认值漏配过一次）。
 */
function sseEndpoint(): string {
  const configured = (import.meta.env.VITE_SSE_URL as string | undefined) ?? ''
  if (configured) {
    return configured
  }

  // https 页面直连明文端口永远连不上，同域反代才是正确默认（Nginx: location = /sse/stream）
  if (location.protocol === 'https:') {
    return '/sse/stream'
  }

  return `http://${location.hostname}:${instancePort(1)}/stream`
}

/**
 * WebSocket 地址。
 *
 * 默认直连本实例的 WS 端口（实例 1 是 8789，与 SSE 分开：一个端口只能跑一种应用层协议）。
 * 生产同样建议走同域反代：`VITE_WS_URL=/ws/stream`，协议由 `ws` / `wss` 自动匹配 ——
 * https 页面连 `ws://` 会被当作混合内容拦掉。
 */
function wsEndpoint(): string {
  const configured = (import.meta.env.VITE_WS_URL as string | undefined) ?? ''
  if (configured) {
    // 相对地址（如 /ws/stream）按当前页面的 ws/wss 协议补全
    if (configured.startsWith('/')) {
      const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:'

      return `${protocol}//${location.host}${configured}`
    }

    return configured
  }
  const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:'

  return `${protocol}//${location.hostname}:${instancePort(2)}/ws`
}

/** 从 JWT 里取 jti：判断「被踢的是不是我这一个令牌」，同账号其它设备不该被误登出 */
function tokenJti(token: string): string {
  try {
    const part = token.split('.')[1] ?? ''
    const normalized = part.replace(/-/g, '+').replace(/_/g, '/')
    const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4)
    const payload = JSON.parse(atob(padded)) as { jti?: string }

    return String(payload.jti ?? '')
  } catch {
    return ''
  }
}

function emit(name: string, data: Record<string, unknown>): void {
  const set = handlers.get(name)
  if (!set) {
    return
  }
  for (const handler of set) {
    try {
      handler(data)
    } catch {
      // 单个订阅者出错不影响其它订阅者
    }
  }
}

function scheduleReconnect(): void {
  if (retryTimer !== null) {
    return
  }
  retryTimer = window.setTimeout(() => {
    retryTimer = null
    connectRealtime()
  }, retryDelay)
  // 1s → 2s → 4s … 最多 30s：断网 30 秒恢复后仍能自动连上
  retryDelay = Math.min(retryDelay * 2, 30_000)
}

/** 事件分发（两种通道共用）：只认白名单里的事件名 */
function dispatch(id: number, name: string, data: Record<string, unknown>): void {
  if (id > lastEventId) {
    lastEventId = id
    try {
      window.sessionStorage.setItem(LAST_ID_KEY, String(id))
    } catch {
      // 存不了就只在内存里记（刷新后从头补发，最多重复收到几条，不会丢）
    }
  }
  if (!EVENT_NAMES.includes(name as RealtimeEventName)) {
    return
  }
  emit(name, data)
}

function connectSource(token: string): void {
  let url: URL
  try {
    url = new URL(sseEndpoint(), location.origin)
  } catch {
    return
  }
  url.searchParams.set('token', token)
  if (lastEventId > 0) {
    url.searchParams.set('last_id', String(lastEventId))
  }

  const current = new EventSource(url.toString())
  source = current

  current.addEventListener('open', () => {
    connected.value = true
    retryDelay = 1000
  })

  for (const name of EVENT_NAMES) {
    current.addEventListener(name, (event) => {
      const message = event as MessageEvent<string>
      let data: Record<string, unknown> = {}
      try {
        data = JSON.parse(message.data) as Record<string, unknown>
      } catch {
        // 非 JSON 的数据按空对象处理（心跳之类不该走到这里，但别让一条坏帧断掉整条连接）
      }
      dispatch(Number(message.lastEventId || 0), name, data)
    })
  }

  current.onerror = () => {
    connected.value = false
    // 主动断开（disconnectRealtime 已把 source 置空）或已被新连接替换：不再重连
    if (source !== current) {
      return
    }
    source = null
    current.close()
    scheduleReconnect()
  }
}

function connectSocket(token: string): void {
  let url: URL
  try {
    url = new URL(wsEndpoint(), location.origin)
  } catch {
    return
  }
  url.searchParams.set('token', token)
  if (lastEventId > 0) {
    url.searchParams.set('last_id', String(lastEventId))
  }

  let current: WebSocket
  try {
    current = new WebSocket(url.toString())
  } catch {
    // 构造失败（地址非法 / 被策略拦截）也要走退避，否则一次失败就永久静默
    scheduleReconnect()

    return
  }
  socket = current

  current.onopen = () => {
    connected.value = true
    retryDelay = 1000
  }

  current.onmessage = (event) => {
    let payload: { id?: unknown; event?: unknown; data?: unknown }
    try {
      payload = JSON.parse(String(event.data)) as typeof payload
    } catch {
      return
    }

    const data =
      typeof payload.data === 'object' && payload.data !== null ? (payload.data as Record<string, unknown>) : {}

    dispatch(Number(payload.id ?? 0), String(payload.event ?? ''), data)
  }

  current.onclose = () => {
    connected.value = false
    // 主动断开或已被新连接替换时 socket 已置空，这里不能再触发重连（否则登出后会自动连回来）
    if (socket !== current) {
      return
    }
    socket = null
    scheduleReconnect()
  }
}

/**
 * 建立连接（幂等）：无令牌 / 已连接 / 正在换票时直接返回。
 *
 * 先换 120 秒的握手票据再用它连，避免会话令牌出现在 URL 里。
 * 换票失败不影响可用性 —— 回退成会话令牌（老后端也照常工作）。
 */
export function connectRealtime(): void {
  if (source || socket || connecting) {
    return
  }

  const userStore = useUserStore()
  if (!userStore.token) {
    return
  }

  connecting = true
  const epoch = ++connectEpoch
  void realtimeTicket()
    .then((result) => String(result?.token ?? ''))
    .catch(() => userStore.token)
    .then((ticket) => {
      connecting = false
      // 换票期间可能已登出（epoch 变了）/ 已被别的调用连上：直接丢弃这次结果
      if (epoch !== connectEpoch || source || socket || !ticket) {
        return
      }
      if (transport === 'ws') {
        connectSocket(ticket)

        return
      }
      connectSource(ticket)
    })
}

/** 断开并停止重连（登出 / 被踢时调用） */
export function disconnectRealtime(): void {
  // 让在途的「换票 → 建连」作废：否则登出后票据回来仍会把连接建起来
  connectEpoch++
  connecting = false

  // 先置空再 close：close 触发的 onclose / onerror 会据此判断「这是主动断开」
  const currentSource = source
  source = null
  currentSource?.close()

  const currentSocket = socket
  socket = null
  currentSocket?.close()

  connected.value = false
  if (retryTimer !== null) {
    window.clearTimeout(retryTimer)
    retryTimer = null
  }

  // 登出 / 被踢：游标一并清掉。换账号登录时不该继承上一个账号的补发位点
  lastEventId = 0
  clearLastId()
}

/** 订阅事件；返回取消订阅函数 */
export function onRealtime(name: RealtimeEventName, handler: Handler): () => void {
  const set = handlers.get(name) ?? new Set<Handler>()
  set.add(handler)
  handlers.set(name, set)

  return () => set.delete(handler)
}

/** 组件内使用：卸载时自动退订 */
export function useRealtime() {
  const cleanups: (() => void)[] = []

  function on(name: RealtimeEventName, handler: Handler): void {
    cleanups.push(onRealtime(name, handler))
  }

  onUnmounted(() => {
    for (const cleanup of cleanups) {
      cleanup()
    }
  })

  return { on, connected: readonly(connected), connect: connectRealtime, disconnect: disconnectRealtime }
}

export { tokenJti }
