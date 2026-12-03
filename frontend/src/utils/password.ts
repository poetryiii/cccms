/**
 * 密码强度校验（前端侧，仅用于即时反馈）。
 *
 * 为什么在前端复制一份规则：用户体验——不填表单时就能看到「哪一条不满足」，
 * 而不是提交后弹一个后端的错误。与 `utils/cron.ts` 同一取舍。
 *
 * **后端才是权威**：`plugin/cccms/support/PasswordPolicy.php` 还包含内置弱口令黑名单
 * 等无法在前端穷举的规则（列表大、易漂移，不适合复制），超长 / 弱口令等拒绝
 * 以后端返回的提示为准。这里只镜像**形状类**规则（长度、字符类别、与身份相同）。
 *
 * 阈值**不再是常量**：由后台「配置管理 → 安全 → 密码最小长度 / 最大长度 / 字符类别数」
 * 决定，随 `GET /config/ui` 的 `security.password` 下发，启动时由 `useAppStore().load()`
 * 写入（见 `setPasswordPolicy`）。这样后台改完阈值立即生效，不必跟着发前端版本。
 */

/** 后端下发的密码形状规则（`security.password_*` 三项） */
export interface PasswordPolicy {
  /** 长度下限 */
  min_length: number
  /** 长度上限，0 = 不限制 */
  max_length: number
  /** 需包含的字符类别数（大写/小写/数字/符号），0 = 不要求 */
  strength: number
}

/**
 * 兜底值：与 `PasswordPolicy.php` 的默认值、`db/seed.sql` 的 `sys_config` 初值保持一致。
 * 只在「拿不到后台配置」时使用（接口失败 / 用户停在那 2.5 秒超时）。
 */
const DEFAULT_POLICY: PasswordPolicy = { min_length: 5, max_length: 64, strength: 2 }

/** 把不可信的数值收进 [min, max]；缺失或非法时回退到兜底值 */
function normalizeInt(value: unknown, min: number, fallback: number, max = Number.POSITIVE_INFINITY): number {
  if (value === null || value === undefined || value === '') return fallback
  const num = Number(value)
  if (!Number.isFinite(num)) return fallback
  return Math.min(max, Math.max(min, Math.trunc(num)))
}

let policy: PasswordPolicy = { ...DEFAULT_POLICY }

/**
 * 写入后台下发的密码策略（应用启动时调用一次）。
 *
 * 传 `undefined` / 空对象 = 回到兜底值；单个字段缺失或非法时**逐项**回退，
 * 不会因为后台少下发一个字段就把整条规则放宽成「不校验」。
 */
export function setPasswordPolicy(next?: Partial<PasswordPolicy> | null): void {
  policy = {
    min_length: normalizeInt(next?.min_length, 1, DEFAULT_POLICY.min_length),
    max_length: normalizeInt(next?.max_length, 0, DEFAULT_POLICY.max_length),
    // 与后端 `min(4, ...)` 同口径：字符类别最多 4 类
    strength: normalizeInt(next?.strength, 0, DEFAULT_POLICY.strength, 4),
  }
}

/** 当前生效的策略（测试与调试用） */
export function getPasswordPolicy(): PasswordPolicy {
  return { ...policy }
}

/** 已包含的字符类别数（大写 / 小写 / 数字 / 符号） */
function classesOf(value: string): number {
  let count = 0
  if (/[a-z]/.test(value)) count++
  if (/[A-Z]/.test(value)) count++
  if (/\d/.test(value)) count++
  if (/[^A-Za-z0-9]/.test(value)) count++
  return count
}

/** 身份信息（用户名 / 昵称），用于拒绝可猜口令 */
export interface PasswordIdentity {
  username?: string
  nickname?: string
}

/**
 * 校验密码，通过返回空串，否则返回提示语。
 *
 * @param value    待校验的密码
 * @param identity 身份信息
 */
export function checkPassword(value: string, identity: PasswordIdentity = {}): string {
  // max_length = 0 表示后台不限制长度（与 `PasswordPolicy::assertValid` 同口径）
  if (policy.max_length > 0 && value.length > policy.max_length) {
    // 先落到短变量：直接把 `policy.max_length` 写进模板会撑破 24 字上限（见 scripts/check-copy-length.mjs）
    const max = policy.max_length
    return `密码最长 ${max} 位`
  }
  if (value.length < policy.min_length) {
    const min = policy.min_length
    return `密码至少 ${min} 位`
  }

  const lower = value.toLowerCase()
  for (const [key, label] of [
    ['username', '用户名'],
    ['nickname', '昵称'],
  ] as const) {
    const item = (identity[key] || '').trim().toLowerCase()
    if (!item) continue
    if (lower === item) {
      return `密码不能与${label}相同`
    }
    // 短于 4 个字符的身份信息不做包含判断，否则误报率过高（与后端一致）
    if (item.length >= 4 && lower.includes(item)) {
      return `密码不能包含${label}`
    }
  }

  if (policy.strength > 0 && classesOf(value) < policy.strength) {
    const need = policy.strength
    return `密码需含 ${need} 类字符`
  }

  return ''
}

/**
 * Element Plus 表单校验器：与 `checkPassword` 同规则，直接挂到 FormRules 上。
 *
 * 身份信息用**取值函数**而不是对象：调用方在 `setup` 阶段就构造 FormRules，
 * 此时表单可能还没填（`form.username` 为空）、store 里的资料也还没拉回来。
 * 传函数才能在每次校验时读到最新值。
 */
export function passwordValidator(getIdentity: () => PasswordIdentity = () => ({})) {
  return (_rule: unknown, value: string, callback: (error?: Error) => void): void => {
    const message = checkPassword(value || '', getIdentity())
    callback(message ? new Error(message) : undefined)
  }
}
