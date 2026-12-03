/**
 * 写请求的幂等键（自动生成）。
 *
 * 为什么不让页面自己传：幂等键的正确定义是「一次用户操作一个 key，失败重试复用」。
 * 但页面有 60+ 个提交入口，靠每个页面记得调用 `genKey()` 的结局一定是有漏 ——
 * 而幂等键恰恰是「漏一个就等于没有」的机制（漏的那个入口照样会重复落库）。
 *
 * 判据是**内容 + 固定时间窗**：
 *   - 同一个接口、同一份请求体，在首次出现后的 `WINDOW_MS` 内再次出现 → 复用同一个 key
 *     （双击 / 弱网重发 / 网关重试）；
 *   - 超出窗口 → 新的 key，正常的新操作不受影响。
 *
 * 窗口从**首次出现**起算，命中不续期：续期会让连续点击把同一把 key 无限延长，
 * 而后端缓存响应 24h，后续真实写入会被当成重放吞掉。
 *
 * 为什么不用「时间戳除法取桶」：固定桶在边界上会漏 —— 间隔 200ms 的两次点击，
 * 若恰好跨桶（如 2.9s 与 3.1s）就会拿到两个 key，幂等在最需要它的时候失效。
 *
 * 为什么窗口是 3 秒：真实操作的两次点击间隔中位数在 300ms 量级，弱网重发通常在 1~2s 内；
 * 而「同一份内容连点两次且都希望落库」在业务上基本不存在（真出现，唯一约束也会拦下）。
 *
 * 键格式必须匹配后端的 `^[A-Za-z0-9._-]{8,64}$`（见 middleware/Idempotency）：`<hash>-<时间戳36进制>`。
 */

/** 参与幂等的写方法（GET 天然幂等，不需要缓存响应） */
const WRITE_METHODS = ['post', 'put', 'patch', 'delete']

/** 滑动窗口：同一份内容在这段时间内重复提交 → 同一次操作 */
const WINDOW_MS = 3000

/**
 * 最近出现过的「内容指纹 → 键」。只用于窗口内复用，不参与业务。
 * 上限 200 条：超过就清掉最旧的一批，避免长驻页面积累成内存泄漏。
 */
const recent = new Map<string, { key: string; at: number }>()

const MAX_ENTRIES = 200

/** 判断某方法是否需要幂等键 */
export function needsIdempotency(method: string): boolean {
  return WRITE_METHODS.includes(method.toLowerCase())
}

/**
 * 生成（或复用）幂等键。
 *
 * @param method HTTP 方法（大小写不敏感）
 * @param url    请求路径（不含 baseURL；后端按 path 做作用域）
 * @param body   请求体（普通对象 / 字符串 / FormData）
 * @param now    当前时间戳（便于测试注入）
 */
export function idempotencyKeyFor(method: string, url: string, body: unknown, now: number = Date.now()): string {
  const source = `${method.toUpperCase()} ${url} ${serialize(body)}`
  const hit = recent.get(source)

  if (hit !== undefined && now - hit.at < WINDOW_MS) {
    // 窗口内重复：复用同一个键，让后端重放首次响应而不是再执行一次。
    // 注意**不刷新 hit.at**：窗口从首次出现起算，到点必定换新键。
    // 刷新时间戳会让「每隔几秒点一次」的连续操作永远停在同一把键上，
    // 而后端按 key 缓存响应 24h —— 后续真实的写入会被当成重放，静默不执行。
    return hit.key
  }

  const key = `${fnv1a(source)}-${now.toString(36)}`
  recent.set(source, { key, at: now })

  if (recent.size > MAX_ENTRIES) {
    const oldest = [...recent.entries()].sort(([, a], [, b]) => a.at - b.at).slice(0, MAX_ENTRIES / 2)
    for (const [k] of oldest) {
      recent.delete(k)
    }
  }

  return key
}

/** 清空记忆（仅测试用：用例之间不能互相影响） */
export function resetIdempotencyCache(): void {
  recent.clear()
}

/**
 * 请求体的稳定序列化。
 *
 * 必须稳定：同一份数据两次构造出的对象即使键顺序不同，也要得到同一个指纹，
 * 否则「双击」的两次请求会算出两个 key，幂等形同虚设。
 */
function serialize(body: unknown): string {
  if (body === undefined || body === null) {
    return ''
  }
  if (typeof body === 'string') {
    return body
  }
  if (typeof FormData !== 'undefined' && body instanceof FormData) {
    // FormData 无法直接序列化：用「字段名 + 文件名」指纹（文件内容相同但对象不同，不参与指纹）
    return [...body.entries()]
      .map(([key, value]) => (typeof value === 'string' ? `${key}=${value}` : `${key}=@${value.name}`))
      .join('&')
  }
  if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
    return body.toString()
  }

  return stableStringify(body)
}

/** 递归按键名排序的 JSON 序列化（数组保持原序：顺序本身就是语义） */
function stableStringify(value: unknown): string {
  if (value === null || typeof value !== 'object') {
    return JSON.stringify(value) ?? ''
  }
  if (Array.isArray(value)) {
    return `[${value.map((item) => stableStringify(item)).join(',')}]`
  }

  const entries = Object.entries(value as Record<string, unknown>)
    .filter(([, v]) => v !== undefined)
    .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))

  return `{${entries.map(([k, v]) => `${JSON.stringify(k)}:${stableStringify(v)}`).join(',')}}`
}

/** FNV-1a 32 位（8 位十六进制）：无依赖、分布够用，仅用于把长串压成短键 */
function fnv1a(input: string): string {
  let hash = 0x811c9dc5
  for (let i = 0; i < input.length; i++) {
    hash ^= input.charCodeAt(i)
    // 乘 16777619，用位移避免大整数溢出精度问题
    hash = (hash + (hash << 1) + (hash << 4) + (hash << 7) + (hash << 8) + (hash << 24)) >>> 0
  }

  return hash.toString(16).padStart(8, '0')
}
