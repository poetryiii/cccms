/**
 * 业务错误码（与后端 `plugin/cccms/support/ErrorCode.php` 一一对应）。
 *
 * 分工：
 *   - `code` 决定「该做什么」（分支、重试、跳登录）；
 *   - `message` 只负责「给人看」，随时可能被本地化 / 改写。
 *
 * 因此**禁止**再按文案分支（`msg.includes('不存在')`），也不要按 HTTP 状态判断业务语义：
 * 一个 422 里既有"参数格式错"也有"用户名已存在"，二者对用户的意义完全不同。
 */
export const ErrorCode = {
  OK: 0,

  // 1xxxx 通用 / 请求层
  BUSINESS_FAILED: 10000,
  PARAM_INVALID: 10001,
  NOT_FOUND: 10002,
  METHOD_NOT_ALLOWED: 10003,
  CONFLICT: 10004,
  RATE_LIMITED: 10005,
  PAYLOAD_TOO_LARGE: 10006,
  UNSUPPORTED_FORMAT: 10007,
  NOT_ACCEPTABLE: 10008,

  // 2xxxx 账号 / 登录态
  UNAUTHORIZED: 20001,
  TOKEN_INVALID: 20002,
  USERNAME_EXISTS: 20003,
  USER_NOT_FOUND: 20004,
  PASSWORD_INVALID: 20005,
  ACCOUNT_DISABLED: 20006,
  LOGIN_THROTTLED: 20007,
  /** 首登 / 被重置后必须先改密码（CheckLogin 会拦下其它接口） */
  PASSWORD_CHANGE_REQUIRED: 20008,

  // 3xxxx 权限 / 租户
  NO_PERMISSION: 30001,
  ROLE_NOT_FOUND: 30002,
  NODE_NOT_FOUND: 30003,
  DATA_SCOPE_DENIED: 30004,
  /** CSRF 令牌缺失 / 过期：需要刷新页面重新取令牌，不是权限不足 */
  CSRF_INVALID: 30006,

  // 4xxxx 文件 / 存储
  UPLOAD_FAILED: 40001,
  FILE_TYPE_DENIED: 40002,
  FILE_TOO_LARGE: 40003,
  FILE_NOT_FOUND: 40004,
  STORAGE_ERROR: 40005,

  // 5xxxx 系统 / 上游
  INTERNAL_ERROR: 50001,
  DB_ERROR: 50002,
  UPSTREAM_ERROR: 50003,
  SERVICE_UNAVAILABLE: 50004,
  CONFIG_ERROR: 50005,
} as const

export type ErrorCodeValue = (typeof ErrorCode)[keyof typeof ErrorCode]

/**
 * 业务异常：请求已经到达业务层，且业务明确拒绝。
 *
 * `code` 是后端返回的业务码，调用方可以直接 `switch`；
 * 网络错误 / 超时**不是** ApiError（那些没有业务码）。
 */
export class ApiError extends Error {
  readonly code: number

  constructor(code: number, message: string) {
    super(message)
    this.name = 'ApiError'
    this.code = code
  }
}

export function isApiError(error: unknown): error is ApiError {
  return error instanceof ApiError
}

/** 是否为某个业务码（含 `ErrorCode.OK` 之类的常量对比） */
export function isErrorCode(error: unknown, code: number): boolean {
  return errorCodeOf(error) === code
}

/**
 * 从任意异常里取业务码。
 *
 * 兼容三种来源：
 *   1. `ApiError`（HTTP 200 但 body.code !== 0 的路径，或调用方自己抛）；
 *   2. axios 错误（HTTP 4xx/5xx，业务码在 `response.data.code`）；
 *   3. 其它异常 → 0（表示"没有业务码"，调用方应按通用失败处理）。
 */
export function errorCodeOf(error: unknown): number {
  if (error instanceof ApiError) {
    return error.code
  }

  const body = (error as { response?: { data?: { code?: unknown } } })?.response?.data
  const code = body?.code

  return typeof code === 'number' ? code : 0
}
