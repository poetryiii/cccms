import { describe, expect, it } from 'vitest'
import { ApiError, ErrorCode, errorCodeOf, isApiError, isErrorCode } from '@/utils/error-code'

describe('业务错误码：errorCodeOf', () => {
  it('ApiError 直接取自带的 code', () => {
    expect(errorCodeOf(new ApiError(ErrorCode.USERNAME_EXISTS, '用户名已存在'))).toBe(20003)
  })

  it('axios 错误从 response.data.code 取（HTTP 4xx 时业务码在响应体里）', () => {
    const error = { response: { status: 422, data: { code: ErrorCode.PARAM_INVALID, message: '参数错误' } } }
    expect(errorCodeOf(error)).toBe(ErrorCode.PARAM_INVALID)
  })

  it('网络错误 / 未知异常返回 0（表示"没有业务码"）', () => {
    expect(errorCodeOf(new Error('Network Error'))).toBe(0)
    expect(errorCodeOf(undefined)).toBe(0)
    expect(errorCodeOf({ response: { data: null } })).toBe(0)
  })
})

describe('业务错误码：类型判断', () => {
  it('isApiError 只认本模块的 ApiError，普通 Error 不算', () => {
    expect(isApiError(new ApiError(ErrorCode.CONFLICT, '冲突'))).toBe(true)
    expect(isApiError(new Error('冲突'))).toBe(false)
  })

  it('isErrorCode 对两种来源都成立', () => {
    expect(isErrorCode(new ApiError(ErrorCode.ACCOUNT_DISABLED, '禁用'), ErrorCode.ACCOUNT_DISABLED)).toBe(true)
    expect(isErrorCode({ response: { data: { code: ErrorCode.TOKEN_INVALID } } }, ErrorCode.TOKEN_INVALID)).toBe(true)
    expect(isErrorCode(new ApiError(ErrorCode.NOT_FOUND, '不存在'), ErrorCode.NO_PERMISSION)).toBe(false)
  })
})
