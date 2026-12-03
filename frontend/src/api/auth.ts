import { http, type RequestConfig } from './request'

/** 签发出来的令牌（登录与「切换租户」重签的形状一致） */
export interface TokenResult {
  token: string
  expires_in: number
  expires_at: number
}

export interface LoginResult {
  token: TokenResult
  user: Record<string, unknown>
}

export interface Profile {
  id: number
  username: string
  nickname: string
  avatar: string
  super_admin: boolean
  roles: string[]
  permissions: string[]
  /** 是否必须先改密（默认账号首登 / 被管理员重置密码后） */
  must_change_password?: boolean
  /** 只读角色：所有需要权限节点的写请求都会被后端拒绝 */
  read_only?: boolean
}

/** 图形验证码（后端未实现时 data 为 null，前端据此隐藏该输入项） */
export interface CaptchaResult {
  captcha_id: string
  image: string
}

export interface LoginParams {
  username: string
  password: string
  captcha?: string
  captcha_id?: string
}

export function login(data: LoginParams) {
  return http.post<LoginResult>('/auth/login', data)
}

/**
 * 登出。
 *
 * 会话令牌经 HttpOnly Cookie 携带（JS 清不掉也不需要清）：即使调用方已先清了
 * 本地内存态，请求依然带着有效会话，服务端能精确作废 jti 并下发过期 Cookie。
 */
export function logout() {
  return http.post<null>('/auth/logout')
}

/**
 * 当前用户资料。
 *
 * `config` 目前只被滑动续期心跳用到（`{ __silent: true }`：失败不弹提示、不推进度条）。
 */
export function me(config?: RequestConfig) {
  return http.get<Profile>('/auth/me', undefined, config)
}

export function captcha() {
  return http.get<CaptchaResult | null>('/auth/captcha')
}

/**
 * 实时通道（SSE / WebSocket）握手票据。
 *
 * `EventSource` / `WebSocket` 都不能带自定义头，令牌只能进 query —— 会话令牌进 URL
 * 就会落到反代 access log 与浏览器历史。票据只有 120 秒、且不能调 REST，
 * 泄露的危害面远小于会话令牌。每次（重）连接前取一张。
 */
export function realtimeTicket() {
  return http.get<{ token: string; expires_in: number }>('/auth/realtime-ticket')
}

export type ResetChannel = 'email' | 'sms'

export interface SendResetCodeParams {
  account: string
  channel: ResetChannel
}

export interface ResetPasswordParams extends SendResetCodeParams {
  code: string
  password: string
}

/** 找回密码：发送验证码（响应统一，不区分账号是否存在） */
export function sendResetCode(data: SendResetCodeParams) {
  return http.post<null>('/auth/actions/send-reset-code', data)
}

/** 找回密码：用验证码重置口令（成功后旧登录全部失效） */
export function resetPassword(data: ResetPasswordParams) {
  return http.post<null>('/auth/actions/reset-password', data)
}
