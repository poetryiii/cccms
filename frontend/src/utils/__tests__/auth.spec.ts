import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  CSRF_COOKIE,
  clearToken,
  getCsrfToken,
  getToken,
  markSessionRestorePending,
  restoreSession,
  setToken,
  tokenTimes,
} from '@/utils/auth'

describe('token 内存副本', () => {
  beforeEach(() => {
    clearToken()
  })

  it('未登录时返回空串（而不是 null，调用方不必再判空）', () => {
    expect(getToken()).toBe('')
  })

  it('写入后能读回，清除后回到空串', () => {
    setToken('abc.def.ghi')
    expect(getToken()).toBe('abc.def.ghi')

    clearToken()
    expect(getToken()).toBe('')
  })

  it('不落在任何 JS 可读的存储里（XSS 带不走凭证）', () => {
    setToken('abc.def.ghi')

    expect(localStorage.getItem('cccms_token')).toBeNull()
    expect(sessionStorage.getItem('cccms_token')).toBeNull()
    expect(document.cookie).not.toContain('abc.def.ghi')
  })

  it('清除是幂等的（重复登出不应报错）', () => {
    clearToken()
    clearToken()
    expect(getToken()).toBe('')
  })
})

describe('CSRF 双提交 Cookie', () => {
  afterEach(() => {
    document.cookie = `${CSRF_COOKIE}=; Max-Age=0; Path=/`
  })

  it('从 Cookie 中读出 CSRF 值', () => {
    document.cookie = `${CSRF_COOKIE}=abc123; Path=/`
    expect(getCsrfToken()).toBe('abc123')
  })

  it('没有 CSRF Cookie 时返回空串（写请求会被服务端拒绝，属预期）', () => {
    document.cookie = `${CSRF_COOKIE}=; Max-Age=0; Path=/`
    expect(getCsrfToken()).toBe('')
  })
})

describe('restoreSession（刷新后用 HttpOnly Cookie 换回内存令牌）', () => {
  const originalFetch = globalThis.fetch

  beforeEach(() => {
    clearToken()
    markSessionRestorePending()
  })

  afterEach(() => {
    globalThis.fetch = originalFetch
    markSessionRestorePending()
  })

  function mockFetch(body: unknown, ok = true) {
    const fetchMock = vi.fn().mockResolvedValue({ ok, json: async () => body } as never)
    globalThis.fetch = fetchMock as never
    return fetchMock
  }

  it('Cookie 有效时换回令牌并写入内存', async () => {
    mockFetch({ code: 0, message: 'ok', data: { token: 'cookie-token', expires_in: 7200 } })

    await expect(restoreSession()).resolves.toBe(true)
    expect(getToken()).toBe('cookie-token')
  })

  it('没有 Cookie 会话（data 为 null）返回 false，不写令牌', async () => {
    mockFetch({ code: 0, message: 'ok', data: null })

    await expect(restoreSession()).resolves.toBe(false)
    expect(getToken()).toBe('')
  })

  it('请求失败返回 false，且不重复打接口', async () => {
    const fetchMock = mockFetch({}, false)

    await expect(restoreSession()).resolves.toBe(false)
    await expect(restoreSession()).resolves.toBe(false)
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })
})

describe('tokenTimes（续期排期用）', () => {
  /** JWT 的第二段是 base64url（无 padding），这里按后端同样的形状造 */
  const encode = (payload: Record<string, unknown>): string =>
    btoa(JSON.stringify(payload)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

  it('取出 iat / exp', () => {
    expect(tokenTimes(`h.${encode({ iat: 1000, exp: 8200 })}.s`)).toEqual({ iat: 1000, exp: 8200 })
  })

  it('缺段 / 非 JSON / 缺时间戳一律返回 null（老令牌不能让续期崩掉）', () => {
    expect(tokenTimes('')).toBeNull()
    expect(tokenTimes('nodots')).toBeNull()
    expect(tokenTimes('h.bm90LWpzb24.s')).toBeNull()
    expect(tokenTimes(`h.${encode({ exp: 8200 })}.s`)).toBeNull()
    // exp <= iat 说明载荷不可信，不排期
    expect(tokenTimes(`h.${encode({ iat: 9000, exp: 8200 })}.s`)).toBeNull()
  })
})
