/**
 * 通用校验正则（纯函数，无依赖、可直接单测）。
 *
 * 抽出来的原因：项目里原先只有 `utils/password.ts`，于是「可信代理 IP」「Redis 地址端口」
 * 「手机号」这类字段只能等提交后由后端报错；而错误信息往往只说明「参数不合法」，
 * 用户要试好几次才知道是格式问题。
 *
 * 只用 `RegExp.test`，不做 trim —— 需要 trim 的场景在调用方（表单弹窗）处理，
 * 这样函数语义单一、可预测。
 */

/** 邮箱（不追求 RFC 的极端写法，覆盖业务里会出现的全部形态） */
export function isEmail(value: string): boolean {
  return /^[\w.+-]+@[\w-]+(\.[\w-]+)+$/.test(value)
}

/** 手机号（中国大陆 11 位） */
export function isPhone(value: string): boolean {
  return /^1[3-9]\d{9}$/.test(value)
}

/**
 * 座机 / 固话：区号 + 号码，允许 `-` 与分机号。
 * 例：010-12345678、0755-1234567-123
 */
export function isTel(value: string): boolean {
  return /^0\d{2,3}-?\d{7,8}(-\d{1,6})?$/.test(value)
}

/** 手机号或座机（部门联系电话这类字段两者都允许） */
export function isPhoneOrTel(value: string): boolean {
  return isPhone(value) || isTel(value)
}

/** 中文姓名：2~20 位汉字，允许「·」 */
export function isChineseName(value: string): boolean {
  return /^[\u4e00-\u9fa5·]{2,20}$/.test(value)
}

/** http(s) 地址 */
export function isUrl(value: string): boolean {
  return /^https?:\/\/[^\s/$.?#].[^\s]*$/i.test(value)
}

/** IPv4（每段 0~255） */
export function isIp(value: string): boolean {
  const parts = value.split('.')
  if (parts.length !== 4) {
    return false
  }
  return parts.every((part) => /^\d{1,3}$/.test(part) && Number(part) <= 255)
}

/** CIDR，如 10.0.0.0/8（可信代理配置用） */
export function isCidr(value: string): boolean {
  const [ip, mask] = value.split('/')
  if (!ip || !isIp(ip)) {
    return false
  }
  const bits = Number(mask)
  return /^\d{1,2}$/.test(String(mask)) && bits >= 0 && bits <= 32
}

/** 端口 1~65535 */
export function isPort(value: string | number): boolean {
  const port = Number(value)
  return Number.isInteger(port) && port > 0 && port <= 65535
}

/** 经度 -180~180（地理定向场景） */
export function isLongitude(value: number): boolean {
  return Number.isFinite(value) && value >= -180 && value <= 180
}

/** 纬度 -90~90 */
export function isLatitude(value: number): boolean {
  return Number.isFinite(value) && value >= -90 && value <= 90
}

/** 正整数（分页、限额、阈值） */
export function isPositiveInteger(value: string | number): boolean {
  return /^[1-9]\d*$/.test(String(value))
}

/** 非负整数（排序值、计数） */
export function isNonNegativeInteger(value: string | number): boolean {
  return /^\d+$/.test(String(value))
}

/** 整数（允许负号） */
export function isInteger(value: string | number): boolean {
  return /^-?\d+$/.test(String(value))
}

/**
 * 长度区间。
 * 用 `Array.from` 计数而不是 `length`：emoji 与部分汉字在 UTF-16 下占两个单元，
 * 用 length 会把「10 个字」判成 12 个。
 */
export function lengthBetween(value: string, min: number, max: number): boolean {
  const count = Array.from(value).length
  return count >= min && count <= max
}

/** 数值区间（含边界） */
export function valueBetween(value: number, min: number, max: number): boolean {
  return Number.isFinite(value) && value >= min && value <= max
}
