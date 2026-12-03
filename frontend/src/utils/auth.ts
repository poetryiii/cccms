/**
 * 会话令牌的内存副本与 CSRF 双提交。
 *
 * ## 令牌只活在内存里
 *
 * 会话令牌由后端以 HttpOnly Cookie 下发（JS 永远读不到），这里的 `token` 只是
 * **内存副本**：滑动续期的排期（按 exp 定时心跳）与实时通道的踢人比对（jti）
 * 需要载荷信息。刷新页面后内存为空，由 `restoreSession()` 用 Cookie 换回一份 ——
 * 标签页关闭即消失，任何 XSS 都无法把凭证带走离线重放。
 */

let memoryToken = ''

export function getToken(): string {
  return memoryToken
}

export function setToken(token: string): void {
  memoryToken = token
}

export function clearToken(): void {
  memoryToken = ''
}

/** CSRF 双提交 Cookie 名（与后端 `CookieAuth::CSRF_COOKIE` 一致） */
export const CSRF_COOKIE = 'cccms_csrf'

/**
 * 读取 CSRF Cookie：写请求复制进 `X-CSRF-Token` 头，与 Cookie 值构成双提交。
 *
 * 该 Cookie 故意**不** HttpOnly —— 它不是凭证，泄露它没用：攻击者站点读不到
 * 本站 Cookie，能诱导浏览器带上 Cookie 却凑不齐请求头那一半。
 */
export function getCsrfToken(): string {
  const match = new RegExp(`(?:^|;\\s*)${CSRF_COOKIE}=([^;]*)`).exec(document.cookie)
  return match ? decodeURIComponent(match[1]) : ''
}

/** 会话恢复只做一次：多次失败不重复打接口 */
let restoreAttempted = false

/**
 * 页面刷新后的会话恢复：用 HttpOnly Cookie 换回一份内存令牌。
 *
 * 直接用 fetch（不走 axios 实例）：401 时不需要全局提示与跳登录 ——
 * 「没有 Cookie 会话」是恢复流程的正常分支，返回 false 由路由守卫处理。
 */
export async function restoreSession(): Promise<boolean> {
  if (memoryToken !== '') {
    return true
  }
  if (restoreAttempted) {
    return false
  }
  restoreAttempted = true

  const base = import.meta.env.VITE_API_BASE ?? '/api/v1'
  try {
    const response = await fetch(`${base}/auth/session`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      return false
    }
    const body = (await response.json()) as { code?: number; data?: { token?: unknown } | null }
    if (body?.code !== 0 || typeof body.data?.token !== 'string' || body.data.token === '') {
      return false
    }
    memoryToken = body.data.token
    return true
  } catch {
    return false
  }
}

/** 主动登出 / 切换账号后允许下一次导航重新尝试恢复 */
export function markSessionRestorePending(): void {
  restoreAttempted = false
}

/** 令牌载荷里本项目会用到的字段（秒级时间戳） */
export interface TokenTimes {
  /** 签发时间 */
  iat: number
  /** 过期时间 */
  exp: number
}

/**
 * 读取令牌的签发 / 过期时间。
 *
 * **不做签名校验**（前端没有密钥，也不需要）：这里只用来安排「什么时候该续期」，
 * 真正的信任边界在后端 `TokenService::verify()`。格式不对（被改坏）一律返回
 * null，调用方按「无法安排」处理即可，不要抛错。
 */
export function tokenTimes(token: string): TokenTimes | null {
  try {
    const part = token.split('.')[1] ?? ''
    if (part === '') {
      return null
    }

    const normalized = part.replace(/-/g, '+').replace(/_/g, '/')
    const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4)
    const payload = JSON.parse(atob(padded)) as { iat?: unknown; exp?: unknown }
    const iat = Number(payload.iat ?? 0)
    const exp = Number(payload.exp ?? 0)

    return Number.isFinite(iat) && Number.isFinite(exp) && exp > iat && iat > 0 ? { iat, exp } : null
  } catch {
    return null
  }
}
