import { beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('@/api/request', () => ({
  http: { post: mocks.post },
}))

import { enqueueTrack, flushTrack, pendingTrackCount, resetTrack } from '@/api/track'
import { clearToken, setToken } from '@/utils/auth'

/**
 * 埋点队列。
 *
 * 守三件事：
 *  1. 未登录不上报（后端要求登录，发出去只会换回 401 并触发无意义的清理）；
 *  2. 满一批立刻发（不能等定时器，否则页面跳转时事件会丢）；
 *  3. 请求失败不重试（埋点是统计，不是业务）。
 */
describe('api/track', () => {
  beforeEach(() => {
    clearToken()
    resetTrack()
    mocks.post.mockReset()
    mocks.post.mockResolvedValue({})
  })

  it('未登录时丢弃事件', () => {
    enqueueTrack({ event: 'menu_view', target: '/cccms/user' })

    expect(pendingTrackCount()).toBe(0)
    expect(mocks.post).not.toHaveBeenCalled()
  })

  it('攒满 20 条立即 flush，字段做截断', () => {
    setToken('token')

    for (let i = 0; i < 20; i++) {
      enqueueTrack({ event: 'button_click', target: `btn.${i}` })
    }

    expect(mocks.post).toHaveBeenCalledTimes(1)
    const [url, body] = mocks.post.mock.calls[0]
    expect(url).toBe('/track')
    expect(body.events).toHaveLength(20)
    expect(body.events[0]).toMatchObject({ event: 'button_click', target: 'btn.0', value: 0, status: 1 })
    expect(pendingTrackCount()).toBe(0)
  })

  it('手动 flush 清空队列，失败不抛错', () => {
    setToken('token')
    mocks.post.mockRejectedValue(new Error('network'))

    enqueueTrack({ event: 'menu_view', target: '/dashboard' })
    flushTrack()

    expect(mocks.post).toHaveBeenCalledTimes(1)
    expect(pendingTrackCount()).toBe(0)
  })

  it('非法事件名不上报', () => {
    setToken('token')
    enqueueTrack({ event: '' })

    expect(mocks.post).not.toHaveBeenCalled()
    expect(pendingTrackCount()).toBe(0)
  })
})
