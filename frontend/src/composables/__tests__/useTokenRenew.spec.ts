import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, type Component } from 'vue'
import { mount } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({ me: vi.fn() }))

vi.mock('@/api/auth', () => ({ me: mocks.me }))

import { useTokenRenew } from '@/composables/useTokenRenew'
import { clearToken, setToken } from '@/utils/auth'

const TTL = 7200
/** 触发点：寿命的 70%，此时剩余 30% 已低于后端的 1/3 窗口 */
const TRIGGER_SECONDS = TTL * 0.7

/** 造一个只有载荷有意义的令牌（前端只读 iat / exp，不验签） */
function makeToken(iat: number, exp: number): string {
  const payload = btoa(JSON.stringify({ iat, exp })).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

  return `header.${payload}.sig`
}

const now = (): number => Math.floor(Date.now() / 1000)

/** 在组件的 onMounted 里装一次（composable 依赖生命周期钩子） */
function boot(): ReturnType<typeof mount> {
  const host: Component = defineComponent({
    setup() {
      useTokenRenew()

      return () => h('div')
    },
  })

  return mount(host)
}

describe('useTokenRenew', () => {
  beforeEach(() => {
    clearToken()
    mocks.me.mockReset()
    mocks.me.mockResolvedValue({} as never)

    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-01-01T00:00:00Z'))
    // 多标签页错峰用的是随机值：固定成 0，触发点才可预测
    vi.spyOn(Math, 'random').mockReturnValue(0)
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it('剩余充足时不打请求（等窗口打开再说）', async () => {
    const iat = now()
    setToken(makeToken(iat, iat + TTL))

    const wrapper = boot()
    await vi.advanceTimersByTimeAsync(60 * 60 * 1000)

    expect(mocks.me).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('走到寿命 70% 时续期一次，并用新令牌重新排期', async () => {
    const iat = now()
    setToken(makeToken(iat, iat + TTL))
    // 模拟 request.ts 的拦截器：后端回写 X-Refresh-Token 后静默替换
    mocks.me.mockImplementation(() => {
      const fresh = now()
      setToken(makeToken(fresh, fresh + TTL))

      return Promise.resolve({} as never)
    })

    const wrapper = boot()

    await vi.advanceTimersByTimeAsync(TRIGGER_SECONDS * 1000)
    expect(mocks.me).toHaveBeenCalledTimes(1)

    // 第二轮：排期跟着新令牌走，而不是停在旧令牌的过期点上
    await vi.advanceTimersByTimeAsync(TRIGGER_SECONDS * 1000 + 1000)
    expect(mocks.me).toHaveBeenCalledTimes(2)

    wrapper.unmount()
  })

  it('后端没换新令牌时稍后重试，而不是一路空转', async () => {
    const iat = now()
    setToken(makeToken(iat, iat + TTL))

    const wrapper = boot()
    await vi.advanceTimersByTimeAsync(TRIGGER_SECONDS * 1000)
    expect(mocks.me).toHaveBeenCalledTimes(1)

    // 5 分钟后重试一次，期间不会连续刷
    await vi.advanceTimersByTimeAsync(60 * 1000)
    expect(mocks.me).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(4 * 60 * 1000)
    expect(mocks.me).toHaveBeenCalledTimes(2)

    wrapper.unmount()
  })

  it('令牌已过期不排期（空转只会打出一串 401）', async () => {
    const iat = now() - 9000
    setToken(makeToken(iat, iat + TTL))

    const wrapper = boot()
    await vi.advanceTimersByTimeAsync(24 * 60 * 60 * 1000)

    expect(mocks.me).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('切回标签页时若已进入窗口，立刻补一次续期', async () => {
    const iat = now() - 4200
    setToken(makeToken(iat, iat + TTL))

    const wrapper = boot()
    await vi.advanceTimersByTimeAsync(1000)
    expect(mocks.me).not.toHaveBeenCalled()

    // 后台定时器被节流：时间过去了，但回调没跑（这里只推进系统时间，不动定时器）
    vi.setSystemTime(new Date(Date.now() + 700 * 1000))
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.advanceTimersByTimeAsync(0)

    expect(mocks.me).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('卸载后不再续期', async () => {
    const iat = now()
    setToken(makeToken(iat, iat + TTL))

    const wrapper = boot()
    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(TTL * 1000)

    expect(mocks.me).not.toHaveBeenCalled()
  })
})
