import axios, { type AxiosInstance, type AxiosRequestConfig, type AxiosResponse } from 'axios'
import { ElMessage } from 'element-plus'
import { currentLocale, t } from '@/locales'
import { clearToken, getCsrfToken, getToken, setToken } from '@/utils/auth'
import { ApiError } from '@/utils/error-code'
import { idempotencyKeyFor, needsIdempotency } from '@/utils/idempotency'
import { progressDone, progressStart } from '@/utils/progress'
import { acquireTraceContext } from '@/utils/trace'
import { getClientProfileHeader } from '@/utils/fingerprint'

export interface ApiEnvelope<T = unknown> {
  code: number
  message: string
  data: T
}

/** 请求级进度条令牌：挂在 config 上，保证 start / done 一一对应 */
interface TrackedConfig {
  __progressToken?: number
  /**
   * 发请求时用的令牌快照。
   *
   * 401 时要用它判断「失效的是不是当前令牌」：多标签页 / 慢请求的场景里，
   * 一个带着**已被替换的旧令牌**的请求回来时如果直接 `clearToken()`，
   * 会把刚登录（或刚续期）拿到的新令牌一起清掉 —— 表现为「刚登录就被踢回登录页」。
   */
  __token?: string
  /**
   * 静默请求：失败不弹全局提示。
   *
   * 只给**用户没有主动触发**的请求用（目前是滑动续期心跳，见 `useTokenRenew`）：
   * 后台自己冒出一句「服务器繁忙」，用户既不知道为什么要重试、也没法处理。
   * 401 不静默 —— 登录失效必须清令牌回登录页，那一刻用户一定要知道。
   */
  __silent?: boolean
}

/** 请求配置：在企业定义字段之外，额外允许 `__silent` 与 `idempotencyKey` */
export interface RequestConfig extends AxiosRequestConfig {
  __silent?: boolean
  /**
   * 关闭自动幂等键（**队列步进 / 轮询类写接口专用**）。
   *
   * 默认所有写请求都会自动带 `Idempotency-Key`，后端按 key 把成功响应缓存 24h 并重放。
   * 但这类接口的语义是「每调用一次，服务端真正往前走一步」（例如按批次推进的同步：
   * 前端拿同一个 `batch_started_at` 反复调用直到 `done`），请求体天然一轮轮完全相同 ——
   * 一旦两次调用落在 3 秒窗口内，第二次数起拿到的都是首次的缓存响应，队列永远不前进，
   * 前端只能一路刷到轮次上限（现象：点一次同步发出成百上千个相同请求）。
   * 所以这类接口必须显式关掉幂等键。
   */
  __noIdempotency?: boolean
  /**
   * 幂等键（写请求专用）。
   *
   * 同一个 key 重复提交时，后端只真正执行一次并重放首次响应（见 middleware/Idempotency）。
   * 用法：**一次用户操作的入口**生成一次（如"打开新增弹窗时"），提交失败重试时复用同一个值；
   * 不要每次调用都新生成 —— 那样等于没有幂等。
   */
  idempotencyKey?: string
}

/**
 * 列表请求的附加配置。
 *
 * 目前只承载 `AbortSignal`：列表页切页 / 改筛选 / 卸载时取消上一次请求，
 * 避免「旧响应回来得比新响应晚」白占后端连接（响应过期还有 `useTable` 的序号兜底，
 * 但请求本身没必要跑完）。
 */
export interface ListRequestConfig {
  signal?: AbortSignal
}

let progressSeq = 0

// 注意用 ?? 而不是 ||：生产若把 VITE_API_BASE 配成空串（同域直连、后端挂在根路径），
// || 会把它误判为"未配置"而回退到 /api/v1，线上就会请求到不存在的前缀。
// 版本号在这里统一拼：调用方（api/*.ts）只写资源路径，不关心 /v1。
const instance: AxiosInstance = axios.create({
  baseURL: import.meta.env.VITE_API_BASE ?? '/api/v1',
  timeout: 15000,
  // 会话令牌经 HttpOnly Cookie 携带：跨域部署时必须显式允许带凭证（同域无副作用）
  withCredentials: true,
})

/** 进度条收尾（成功/失败/超时/取消都要走到），避免进度条卡住 */
function endProgress(config?: TrackedConfig): void {
  const token = config?.__progressToken
  if (token !== undefined) {
    progressDone(token)
  }
}

/**
 * 取操作 ID：优先响应体（`Result::fail` 会带上 `action_id`），其次 `trace_id`。
 *
 * 提示里给的是**操作 ID**：一次失败用户想查的是"这次操作发了什么"，
 * 而不是孤零零的一条请求；后端保留 `trace_id` 作为兜底。
 */
function responseActionId(response?: { data?: unknown }): string {
  const body = response?.data as { action_id?: unknown; trace_id?: unknown } | undefined

  if (typeof body?.action_id === 'string' && body.action_id) {
    return body.action_id
  }
  if (typeof body?.trace_id === 'string' && body.trace_id) {
    return body.trace_id
  }

  return ''
}

/** 报错文案带上操作 ID（没有则原样返回），便于复制后到日志页检索 */
function withActionId(message: string, actionId: string): string {
  return actionId ? `${message}${t('core.common.actionIdSuffix', { id: actionId })}` : message
}

/**
 * 后端没给 message 时按状态码兜底。
 *
 * 「请求错误 (429)」对用户等于没说；「操作过于频繁，请稍后再试」才知道该等一会儿。
 * 只做三个最常见的（限流 / 无权限 / 服务端不可用），其余保持原样 —— 不猜业务语义。
 */
function statusFallback(status: number): string {
  if (status === 429) {
    return t('core.common.rateLimited')
  }
  if (status === 403) {
    return t('core.common.forbiddenRequest')
  }
  if (status >= 500) {
    return t('core.common.serverBusy')
  }
  return t('core.common.requestError', { status })
}

instance.interceptors.request.use((config) => {
  const token = getToken()
  // 记录本次请求实际使用的令牌（可能为空串），供 401 分支判断归属
  ;(config as typeof config & TrackedConfig).__token = token

  // CSRF 双提交：写请求把 CSRF Cookie 复制进请求头（会话令牌走 HttpOnly Cookie，
  // 浏览器自动附带；攻击者站点能带上 Cookie 却读不到值，凑不齐这一半）
  const method = String(config.method ?? 'get').toLowerCase()
  if (method !== 'get') {
    config.headers['X-CSRF-Token'] = getCsrfToken()
  }

  // 幂等键：写请求默认自动生成（同内容 + 3 秒窗口内视为同一次操作）。
  // 页面显式传了 `idempotencyKey`（一次操作一次生成、重试复用）时以页面为准；
  // 传了 `__noIdempotency` 的（队列步进 / 轮询）一律不带 —— 否则会命中后端响应重放，
  // 队列永远不前进（见 RequestConfig.__noIdempotency 的说明）。
  if (
    needsIdempotency(method) &&
    !(config as RequestConfig).__noIdempotency &&
    config.headers['Idempotency-Key'] === undefined
  ) {
    config.headers['Idempotency-Key'] = idempotencyKeyFor(method, String(config.url ?? ''), config.data)
  }

  // 带上当前语言，后端据此返回对应语言的错误文案（优先 ?lang=，其次该请求头）
  config.headers['Accept-Language'] = currentLocale.value

  // 设备画像：一次性算好的浏览器指纹（base64 JSON），供后端审计/风控比对。
  // 采集失败返回空串，这里不发送该头即可（后端视为无画像，自动降级）。
  const clientProfile = getClientProfileHeader()
  if (clientProfile) {
    config.headers['X-Client-Profile'] = clientProfile
  }

  // 操作 / 会话 ID：一次操作的多个请求共用同一 action，刷新页面即换 session。
  // 写请求会开启新操作（见 utils/trace.ts 的边界规则），后端按 action 聚合成链路。
  const context = acquireTraceContext(String(config.method ?? 'GET'))
  config.headers['X-Action-Id'] = context.actionId
  config.headers['X-Session-Id'] = context.sessionId

  // 前端发版标识：后端日志能区分「旧前端 + 新接口」这种最难排查的组合
  // （dev 下没有注入 buildId，留空即可，后端按"未知"处理）
  if (typeof __BUILD_ID__ === 'string' && __BUILD_ID__ !== '') {
    config.headers['X-Client-Build'] = __BUILD_ID__
  }

  // 每个请求都推进度条：并发请求按令牌聚合，全部结束才收尾。
  // 静默请求（后台心跳）不推：空闲页面上凭空闪一条进度条，用户只会觉得「系统在抽风」
  const tracked = config as typeof config & TrackedConfig
  if (!tracked.__silent && tracked.__progressToken === undefined) {
    tracked.__progressToken = ++progressSeq
    progressStart(tracked.__progressToken)
  }
  return config
})

/** 401 风暴时避免反复写 hash 触发重复跳转 */
let redirecting = false

/*
 * GET 重试。
 *
 * 只重试「网络没通 / 5xx」的 **GET**：写请求一律不重试 —— 后端没做幂等，
 * 重试一次就可能重复创建订单、重复扣额度。排除项还有三个：
 *  - 带 `signal` 的请求（列表页主动取消，重试等于跟用户的取消对着干）；
 *  - blob 下载（导出任务重试会重复生成文件、重复占用后端队列）；
 *  - 4xx（重试不会让 403 / 422 变成成功）。
 */
const RETRY_MAX = 2
/** 线性退避：第 1 次 250ms，第 2 次 500ms。够躲过瞬时抖动，又不至于让用户等太久。 */
const RETRY_BASE_DELAY = 250

interface RetryableConfig extends AxiosRequestConfig {
  __retryCount?: number
  __progressToken?: number
  __token?: string
}

function shouldRetry(error: unknown): boolean {
  const config = (error as { config?: RetryableConfig })?.config
  if (!config || String(config.method ?? '').toLowerCase() !== 'get') {
    return false
  }
  if (config.signal || config.responseType === 'blob') {
    return false
  }
  if ((config.__retryCount ?? 0) >= RETRY_MAX) {
    return false
  }
  // 无 response = 传输层失败（断网 / 连接被重置），这类最值得重试
  const status = (error as { response?: { status?: number } })?.response?.status
  return status === undefined || status >= 500
}

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => window.setTimeout(resolve, ms))
}

instance.interceptors.response.use(
  (response) => {
    endProgress(response.config as TrackedConfig)

    // 滑动续期：后端在令牌剩余有效期不足 1/3 时回写新令牌，这里静默替换。
    // 必须放在 blob 分支之前 —— 导出类请求也走同一个拦截器，否则会漏掉续期。
    const renewed = response.headers['x-refresh-token']
    if (typeof renewed === 'string' && renewed) {
      setToken(renewed)
    }

    // 文件下载（CSV 导出）：保留完整响应，调用方需要读 Content-Disposition 里的文件名
    if (response.config.responseType === 'blob') {
      return response as never
    }

    const body = response.data as ApiEnvelope
    if (body && typeof body === 'object' && 'code' in body) {
      if (body.code === 0) {
        return body.data as never
      }
      const failed = withActionId(body.message || t('core.common.requestFailed'), responseActionId(response))
      ElMessage.error(failed)
      // 带上业务码：调用方可以 isErrorCode(e, ErrorCode.USERNAME_EXISTS) 精确分支
      return Promise.reject(new ApiError(body.code, failed))
    }
    return body as never
  },
  async (error) => {
    endProgress(error?.config as TrackedConfig | undefined)

    // 主动取消不是错误：useTable 在翻页 / 改筛选 / 组件卸载时会 abort 上一次请求，
    // 这里若继续往下走会命中 status 为空的兜底分支，表现为「每切一次页弹一次网络错误」。
    if (axios.isCancel(error) || (error as { code?: string })?.code === 'ERR_CANCELED') {
      return Promise.reject(error)
    }

    // 续期令牌也可能挂在错误响应上（例如这次请求本身 422 / 500）。
    // 不接住就等于把服务端刚 rotate 出来的会话丢掉：旧令牌到期后用户被迫重新登录，
    // 在线列表里也再查不到这个人。
    const renewedOnError = error?.response?.headers?.['x-refresh-token']
    if (typeof renewedOnError === 'string' && renewedOnError) {
      setToken(renewedOnError)
    }

    // 重试要放在「弹错误提示」之前：中间失败不该让用户看到三条一样的红字
    if (shouldRetry(error)) {
      const retryConfig = (error as { config: RetryableConfig }).config
      retryConfig.__retryCount = (retryConfig.__retryCount ?? 0) + 1
      await sleep(RETRY_BASE_DELAY * retryConfig.__retryCount)
      // 重新走一遍完整链路（拦截器会重新取令牌 / 语言 / 进度条令牌）
      return instance.request(retryConfig)
    }

    const status = error?.response?.status
    // 只有字符串才当文案：blob 下载失败时 `data` 是 Blob，直接塞进 ElMessage 会显示 "[object Blob]"
    const rawMessage = error?.response?.data?.message
    const message = typeof rawMessage === 'string' ? rawMessage : ''
    const actionId = responseActionId(error?.response)

    if (status === 401) {
      // 只有「当前令牌」失效才动登录态。旧令牌（已被重新登录或续期替换）返回的 401
      // 属于过期请求，直接丢弃：否则多标签页里任何一个残留请求回来，都会把刚登录
      // 的新令牌一起清掉，表现为「登录上没一会儿就被踢回登录页」。
      const sentToken = (error?.config as TrackedConfig | undefined)?.__token
      if (typeof sentToken === 'string' && sentToken !== getToken()) {
        return Promise.reject(error)
      }

      // 已登录态失效时用户看不到日志页，这里不追加操作 ID，避免提示变长
      clearToken()
      // 提示必须和跳转同一个闸门：一个页面并发 5 个请求时，5 个 401 会各弹一条「登录已失效」
      if (!redirecting && !window.location.hash.startsWith('#/login')) {
        redirecting = true
        ElMessage.error(message || t('core.common.loginExpired'))

        // 带上当前地址：重新登录后回到出错前那一页，而不是一律回工作台
        const current = window.location.hash.replace(/^#/, '')
        const back = current !== '' && !current.startsWith('/login') ? `?redirect=${encodeURIComponent(current)}` : ''

        // 动态路由与标签页都在内存里：不清掉的话，换账号登录会残留上一个账号的菜单。
        // 用动态 import 避免 request ←→ router ←→ store 的循环依赖。
        //
        // 闸门在 finally 里释放，不靠定时器：hash 一落到登录页，后续 401 就会被上面那个
        // `hash.startsWith('#/login')` 挡住，锁已经没必要了。定时器的写法在模块加载失败时
        // 会把 redirecting 永久卡在 true，之后所有 401 都既不提示也不跳转。
        void import('@/router')
          .then(({ resetAfterLogout }) => {
            resetAfterLogout()
            window.location.hash = `#/login${back}`
          })
          .finally(() => {
            redirecting = false
          })
      }
    } else if ((error?.config as TrackedConfig | undefined)?.__silent === true) {
      // 后台心跳（如滑动续期）：失败就失败，等下一次排期重试，不弹红字打扰用户。
      // 401 已在上面处理完 —— 登录失效必须提示并回登录页，不静默。
    } else if (status && error?.config?.responseType === 'blob' && error?.response?.data instanceof Blob) {
      // blob 下载类请求（导出文件）的错误响应体也是 Blob，读不出后端 message：
      // 异步解析出 JSON 里的 message 再提示（如「所选登录账号下没有业务账号」），
      // 而不是只给一句笼统的「请求错误(422)」
      error.response.data
        .text()
        .then((text: string) => {
          try {
            const parsed = JSON.parse(text) as { message?: string; action_id?: string; trace_id?: string }
            const failed = parsed.message || statusFallback(status)
            ElMessage.error(withActionId(failed, parsed.action_id || parsed.trace_id || actionId))
          } catch {
            ElMessage.error(withActionId(statusFallback(status), actionId))
          }
        })
        .catch(() => ElMessage.error(withActionId(statusFallback(status), actionId)))
    } else if (status) {
      ElMessage.error(withActionId(message || statusFallback(status), actionId))
    } else {
      ElMessage.error(t('core.common.networkError'))
    }
    return Promise.reject(error)
  },
)

/*
 * GET 在途去重。
 *
 * 场景：仪表盘 + 侧栏角标 + 抽屉同时要 `/config/ui` 或同一份字典，
 * 以前会并发打三次同样的请求（后端三次查询，进度条也会被拉长）。
 *
 * 三条边界，都是有意的：
 *  1. **只对 GET**（写请求去重等于吞掉一次真实操作）；
 *  2. **带 `signal` 的请求不参与**：列表页会主动 abort 上一次请求，
 *     共享同一个 Promise 时，一方的取消会连带把另一方的结果打断；
 *  3. 以「url + params + 当前令牌」为键：换账号后不会复用到别人的响应。
 */
const inflightGets = new Map<string, Promise<unknown>>()

function dedupeKey(url: string, params: unknown): string {
  return `${url}|${JSON.stringify(params ?? {})}|${getToken()}`
}

export const http = {
  get<T = unknown>(url: string, params?: Record<string, unknown>, config?: RequestConfig): Promise<T> {
    const request = { ...config, params }
    if (config?.signal) {
      return instance.get(url, request) as unknown as Promise<T>
    }

    const key = dedupeKey(url, params)
    const existing = inflightGets.get(key)
    if (existing) {
      return existing as Promise<T>
    }

    const pending = (instance.get(url, request) as unknown as Promise<T>).finally(() => {
      inflightGets.delete(key)
    })
    inflightGets.set(key, pending)
    return pending
  },
  post<T = unknown>(url: string, data?: unknown, config?: RequestConfig): Promise<T> {
    return write('post', url, data, config)
  },
  /**
   * PUT：全量更新资源（`PUT /user/{id}`）。
   *
   * 与 POST 一样自动带幂等键与 CSRF 头（见请求拦截器）：语义上 PUT 是幂等的，
   * 但"幂等"指的是"重复执行结果相同"，不是"不会重复写库" —— 没有 Idempotency-Key
   * 时，连带副作用的更新仍会执行两次（例如同时写审计链与关联表）。
   */
  put<T = unknown>(url: string, data?: unknown, config?: RequestConfig): Promise<T> {
    return write('put', url, data, config)
  },
  /** PATCH：局部更新（只提交变化的字段） */
  patch<T = unknown>(url: string, data?: unknown, config?: RequestConfig): Promise<T> {
    return write('patch', url, data, config)
  },
  /**
   * DELETE：删除资源（行标识在路径里，不带请求体）。
   *
   * 命名用 `del` 而不是 `delete`：`delete` 是 JS 保留字，作为对象属性虽然合法，
   * 但 `http.delete(...)` 在部分旧构建链路里会被误当成运算符处理。
   */
  del<T = unknown>(url: string, config?: RequestConfig): Promise<T> {
    return write('delete', url, undefined, config)
  },
}

/**
 * 写请求的公共出口：幂等键走请求头，不污染请求体（后端按「用户 + 方法 + 路径 + key」去重）。
 *
 * `__noIdempotency` 时显式把请求头置成空串：拦截器据此不再生成 key，后端 `trim` 后
 * 视为「无幂等」照常执行。这里不依赖自定义 config 字段能否穿过 axios（不同版本行为不同），
 * 用请求头表达才是确定的。
 */
function write<T>(
  method: 'post' | 'put' | 'patch' | 'delete',
  url: string,
  data: unknown,
  config?: RequestConfig,
): Promise<T> {
  const headers = config?.__noIdempotency
    ? { ...(config.headers ?? {}), 'Idempotency-Key': '' }
    : config?.idempotencyKey !== undefined
      ? { ...(config.headers ?? {}), 'Idempotency-Key': config.idempotencyKey }
      : config?.headers

  return instance.request({
    ...config,
    method,
    url,
    data,
    headers,
  }) as unknown as Promise<T>
}

/** 从 Content-Disposition 解析文件名（优先 RFC 5987 的 filename*） */
function filenameFromDisposition(disposition: string): string {
  const star = /filename\*=(?:UTF-8'')?([^;]+)/i.exec(disposition)
  if (star?.[1]) {
    try {
      return decodeURIComponent(star[1].trim().replace(/^"|"$/g, ''))
    } catch {
      // 解码失败则回落到普通 filename
    }
  }

  const plain = /filename="?([^";]+)"?/i.exec(disposition)
  return plain?.[1] ? plain[1].trim() : ''
}

/** 触发 blob 下载：文件名取 Content-Disposition，拿不到时用 fallbackName */
function triggerBlobDownload(response: AxiosResponse<Blob>, fallbackName: string): void {
  const name = filenameFromDisposition(String(response.headers['content-disposition'] ?? '')) || fallbackName
  const objectUrl = URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = objectUrl
  link.download = name
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(objectUrl)
}

/**
 * 下载后端返回的文件（CSV 导出）。
 *
 * 复用同一个 axios 实例：自动带鉴权头、401 处理与进度条；
 * 文件名取 `Content-Disposition`，拿不到时用 `fallbackName`。
 */
export async function downloadFile(
  url: string,
  params?: Record<string, unknown>,
  fallbackName = 'export.csv',
): Promise<void> {
  // 导出类请求不受全局 15s 超时约束：大表 CSV 生成耗时不可控
  const response = (await instance.get(url, {
    params,
    responseType: 'blob',
    timeout: 0,
  })) as unknown as AxiosResponse<Blob>
  triggerBlobDownload(response, fallbackName)
}

/**
 * POST 版文件下载（导出模板等需要带 body 参数的接口）。
 *
 * 返回后端 `X-Export-Rows` 响应头里的导出行数（拿不到返回 null），
 * 调用方可据此提示「导出成功，共 N 条」。
 */
export async function downloadFileByPost(
  url: string,
  data?: unknown,
  fallbackName = 'export.xlsx',
): Promise<number | null> {
  const response = (await instance.post(url, data, {
    responseType: 'blob',
    timeout: 0,
  })) as unknown as AxiosResponse<Blob>
  triggerBlobDownload(response, fallbackName)

  const total = Number(response.headers['x-export-rows'] ?? '')
  return total > 0 ? total : null
}

export default instance
