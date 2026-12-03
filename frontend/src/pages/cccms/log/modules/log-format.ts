/**
 * 日志页的展示格式化。
 *
 * 全部是**纯函数**（不碰 `t()`、不读 store），从 `index.vue` 里抽出来的原因有两个：
 *   1. 表格单元格、详情抽屉、设备分析面板都在用同一批「状态码 → 颜色」「UA → 系统/浏览器」规则，
 *      原先散在一个 2258 行的页面里，改一处要全文搜；
 *   2. 抽成纯函数后才能写单测 —— 这些规则看着简单，实际是「200 绿 / 4xx 橙 / 5xx 红」
 *      这类口径，写错不会报错，只会让整屏颜色说反话。
 *
 * i18n 相关的（风险等级文案）只返回**文案 key**，由调用方 `t()`，
 * 这样本模块不依赖 vue-i18n 上下文，可以直接在测试里跑。
 */

/** 参数 / 结果都按 JSON 存：能解析就缩进展示，否则原样返回（超长会被截断，JSON 不完整） */
export function pretty(raw?: string): string {
  if (!raw) {
    return '—'
  }
  try {
    return JSON.stringify(JSON.parse(raw), null, 2)
  } catch {
    return raw
  }
}

/** 状态码 → el-tag 类型（2xx 成功、3xx 警告、其余失败） */
export function statusTag(code?: number): 'success' | 'warning' | 'danger' {
  if (!code) {
    return 'danger'
  }
  if (code < 300) {
    return 'success'
  }

  return code < 400 ? 'warning' : 'danger'
}

/** 状态码 → 文字色 class（与抽屉里的状态标签同色系） */
export function statusTone(code?: number): string {
  const tone = statusTag(code)

  return tone === 'success' ? 'is-ok' : tone === 'warning' ? 'is-warn' : 'is-danger'
}

/** 请求方法 → 语义色 class（读 / 写 / 删一眼区分） */
export function methodTone(method: string): string {
  switch (String(method).toUpperCase()) {
    case 'GET':
    case 'HEAD':
    case 'OPTIONS':
      return 'is-read'
    case 'POST':
      return 'is-create'
    case 'PUT':
    case 'PATCH':
      return 'is-update'
    case 'DELETE':
      return 'is-delete'
    default:
      return 'is-other'
  }
}

/** 从 UA 粗略解析操作系统（无采集数据时的兜底展示） */
export function uaOsOf(ua: string): string {
  if (!ua) {
    return ''
  }
  if (/windows/i.test(ua)) return 'Windows'
  if (/android/i.test(ua)) return 'Android'
  if (/iphone|ipad|ipod/i.test(ua)) return 'iOS'
  if (/mac os|macintosh/i.test(ua)) return 'macOS'
  if (/cros/i.test(ua)) return 'ChromeOS'
  if (/linux/i.test(ua)) return 'Linux'

  return ''
}

/** 从 UA 粗略解析浏览器名 + 主版本（无采集数据时的兜底展示） */
export function uaBrowserOf(ua: string): string {
  if (!ua) {
    return ''
  }
  const major = (v?: string) => (v ? v.split('.')[0] : '')
  let m = ua.match(/MicroMessenger\/([\d.]+)/i)
  if (m) return `微信 ${major(m[1])}`
  m = ua.match(/Edg(?:e|A|iOS)?\/([\d.]+)/i)
  if (m) return `Edge ${major(m[1])}`
  m = ua.match(/OPR\/([\d.]+)/i)
  if (m) return `Opera ${major(m[1])}`
  m = ua.match(/Firefox\/([\d.]+)/i)
  if (m) return `Firefox ${major(m[1])}`
  m = ua.match(/(?:Chrome|CriOS)\/([\d.]+)/i)
  if (m) return `Chrome ${major(m[1])}`
  m = ua.match(/Version\/([\d.]+).*Safari/i)
  if (m) return `Safari ${major(m[1])}`

  return ''
}

/**
 * 风险等级 → i18n key。
 *
 * 后端 / 数据库可能给字符串（`'2'`），统一 `Number()` 后再判，避免 `'2' === 2` 为假。
 */
export function riskKeyOf(level?: number | string): string {
  const n = Number(level ?? 0)
  if (n === 2) {
    return 'cccms.log.riskHigh'
  }
  if (n === 1) {
    return 'cccms.log.riskWarn'
  }

  return 'cccms.log.riskOk'
}

/** 风险等级 → el-tag 类型（el-tag 没有 error，高风险用 danger） */
export function riskTagTone(level?: number | string): 'danger' | 'warning' | 'success' {
  const n = Number(level ?? 0)
  if (n === 2) {
    return 'danger'
  }
  if (n === 1) {
    return 'warning'
  }

  return 'success'
}
