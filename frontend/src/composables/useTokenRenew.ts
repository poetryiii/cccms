import { onBeforeUnmount, onMounted } from 'vue'
import { me } from '@/api/auth'
import { getToken, tokenTimes, type TokenTimes } from '@/utils/auth'

/**
 * 令牌滑动续期（前端主动那一半）。
 *
 * ## 为什么需要它
 *
 * 后端 `CheckLogin` 只在**收到请求**时判断「剩余不足 TTL 的 1/3」并签发新令牌
 * （响应头 `X-Refresh-Token`，由 `api/request.ts` 静默替换）。也就是说：
 * 纯靠后端的话，续期的前提是「恰好有一次请求落进那 1/3 的窗口」。
 * 后台是常驻系统 —— 页面开着不动、去吃个饭、挂着过夜都很常见，窗口里一个请求都没有，
 * 令牌就按时到期，下一次点击直接 401 被踢回登录页，看起来就是「说好的自动续期没有生效」。
 *
 * 这里补上时间驱动的一半：按令牌自己的寿命排一个定时器，到点主动打一次请求，
 * 让后端有机会换新令牌。业务代码完全不用关心，用户也看不到任何变化。
 *
 * ## 三个刻意的取值
 *
 *   - 触发点 = 寿命的 70%（`TRIGGER_RATIO`）：此时剩余 30%，已经低于后端的 1/3，
 *     必然命中续期；留出的余量用来吸收后台标签页的定时器节流（最慢约 1 分钟一次）；
 *   - 多标签页随机错峰（`JITTER_MS`）：各标签页共享 localStorage，谁先换新令牌
 *     其余的就用新的；不错峰则几个标签页会同时打请求，在在线列表里刷出重复会话；
 *   - 已过期的令牌不排期（见 `schedule()`）：余额为 0 时任何请求都是 401，
 *     在这里空转只会打出一串无意义的请求，交给拦截器统一登出。
 *
 * 另外两个「补漏」入口：切回标签页（定时器可能被节流 / 挂起）与其它标签页换了
 * 令牌（`storage` 事件）——都只是重新排期，不会额外发请求。
 */
export function useTokenRenew(): void {
  /** 与后端 `TokenService::RENEW_RATIO` 对齐：剩余不足寿命的 1/3 才会真正换新令牌 */
  const RENEW_RATIO = 3
  /** 走到寿命的这个比例就主动续期：此时剩余 30% < 1/3，后端必定换新 */
  const TRIGGER_RATIO = 0.7
  /** 多标签页错峰窗口 */
  const JITTER_MS = 60_000
  /** 错峰量的上限：令牌寿命的 5%，保证触发点始终留在「剩余 25% 以上」 */
  const MAX_JITTER_RATIO = 0.05
  /** 后端没换新（TTL 被调大 / 与服务器存在时钟偏差）时的重试间隔 */
  const RETRY_MS = 5 * 60_000
  /** setTimeout 的上限（≈24.8 天），超出会被当成 0 立即执行 */
  const MAX_DELAY = 2_147_483_647

  let timer: number | undefined
  /** 正在续期中：定时器与「切回标签页」可能同时命中，别打两次 */
  let running = false
  let disposed = false

  function clearTimer(): void {
    if (timer !== undefined) {
      window.clearTimeout(timer)
      timer = undefined
    }
  }

  /** 是否已进入续期窗口：剩余有效期不足令牌寿命的 1/3 */
  function inWindow(times: TokenTimes): boolean {
    const life = times.exp - times.iat
    const left = times.exp - Date.now() / 1000

    return left > 0 && left < life / RENEW_RATIO
  }

  /** 按下一次「该续期」的时刻排期；令牌不可用 / 已过期则什么也不做 */
  function schedule(): void {
    clearTimer()
    if (disposed) {
      return
    }

    const times = tokenTimes(getToken())
    if (times === null) {
      return
    }

    const now = Date.now()
    if (times.exp * 1000 <= now) {
      return
    }

    const life = (times.exp - times.iat) * 1000
    // 错峰量按寿命比例封顶：TTL 被调得很短（如联调时设 60 秒）时，
    // 固定 1 分钟的随机量会把触发点推到过期之后
    const jitter = Math.min(JITTER_MS, life * MAX_JITTER_RATIO)
    const at = times.iat * 1000 + life * TRIGGER_RATIO + Math.random() * jitter
    timer = window.setTimeout(onTimer, Math.min(Math.max(at - now, 0), MAX_DELAY))
  }

  function onTimer(): void {
    timer = undefined
    void renew()
  }

  /**
   * 打一次已鉴权请求让后端续期。
   *
   * 用 `/auth/me`：只需要登录态（`#[NoAuth]`，不依赖任何权限点）、没有副作用，
   * 比新建一个「专门续期」的接口更省事；换成任何别的已鉴权接口效果一样。
   * `__silent` 让这次后台请求不弹错误提示、不推顶部进度条 —— 用户什么都没点，
   * 不该看到任何动静。
   */
  async function renew(): Promise<void> {
    if (disposed || running) {
      return
    }

    const before = getToken()
    const times = tokenTimes(before)
    if (times === null) {
      return
    }
    // 还没进窗口（别的标签页已经换过令牌 / 系统时钟被调整）：按当前令牌重新排期
    if (!inWindow(times)) {
      schedule()
      return
    }

    running = true
    try {
      await me({ __silent: true })
    } catch {
      // 401 由拦截器统一清令牌 + 跳登录；网络抖动等下一次重试，不打扰用户
    } finally {
      running = false
    }

    if (disposed) {
      return
    }
    if (getToken() === before) {
      // 后端没换新令牌：过一会儿再试（不重排到 70% 那个点，那已经是过去时刻）
      clearTimer()
      timer = window.setTimeout(onTimer, RETRY_MS)
      return
    }
    schedule()
  }

  /** 切回标签页：定时器在后台可能被节流甚至挂起，这里按当前令牌重新判断一次 */
  function onVisibilityChange(): void {
    if (document.visibilityState !== 'visible') {
      return
    }
    void renew()
  }

  /** 其它标签页换了令牌（登录 / 续期 / 切换租户）：本页排期要跟着换 */
  function onStorage(event: StorageEvent): void {
    if (event.key === 'cccms_token') {
      schedule()
    }
  }

  onMounted(() => {
    schedule()
    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('storage', onStorage)
  })

  onBeforeUnmount(() => {
    disposed = true
    clearTimer()
    document.removeEventListener('visibilitychange', onVisibilityChange)
    window.removeEventListener('storage', onStorage)
  })
}
