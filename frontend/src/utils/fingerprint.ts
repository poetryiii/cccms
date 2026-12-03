/**
 * 浏览器设备画像采集（借鉴 who.1ms.dog 的「网站眼里的你」）。
 *
 * 在浏览器里一次性读出「任何网站都能悄悄拿到」的特征，随请求放进
 * `X-Client-Profile` 头，交给后端做审计与风险比对（见后端 ClientProfile 中间件）。
 *
 * 设计取舍：
 *   - 只采**风控有用**的子集：时区 / 语言 / 平台 / 屏幕 / CPU / 显卡 / Canvas / WebGL / 字体；
 *   - 结果在模块内缓存，**每个页面会话只算一次**（Canvas/WebGL 有开销，不能每请求重算）；
 *   - 只上报原始特征，`device_fp` 由**后端**派生（避免前端每请求伪造）；
 *   - 任何一步失败都降级为空，不阻断请求。
 */

let cachedHeader: string | null = null

/** 53 位字符串哈希（同步、稳定，足够做指纹聚合，不用于安全） */
function cyrb53(str: string, seed = 0): string {
  let h1 = 0xdeadbeef ^ seed
  let h2 = 0x41c6ce57 ^ seed
  for (let i = 0; i < str.length; i++) {
    const ch = str.charCodeAt(i)
    h1 = Math.imul(h1 ^ ch, 2654435761)
    h2 = Math.imul(h2 ^ ch, 1597334677)
  }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909)
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909)
  return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(16)
}

/** UTF-8 安全的 base64（不依赖已废弃的 escape/unescape） */
function toBase64(str: string): string {
  const bytes = new TextEncoder().encode(str)
  let bin = ''
  for (const b of bytes) {
    bin += String.fromCharCode(b)
  }
  return btoa(bin)
}

/** Canvas 指纹：不同系统/显卡/字体下同一段文字的像素输出有细微差异 */
function canvasHash(): string {
  try {
    const canvas = document.createElement('canvas')
    canvas.width = 240
    canvas.height = 60
    const ctx = canvas.getContext('2d')
    if (!ctx) {
      return ''
    }
    ctx.textBaseline = 'top'
    ctx.font = "14px 'Arial'"
    ctx.fillStyle = '#f60'
    ctx.fillRect(0, 0, 120, 30)
    ctx.fillStyle = '#069'
    ctx.fillText('CCCMS-指纹-abc123', 2, 15)
    ctx.fillStyle = 'rgba(102,204,0,0.7)'
    ctx.fillText('CCCMS-指纹-abc123', 4, 20)
    return cyrb53(canvas.toDataURL())
  } catch {
    return ''
  }
}

/** WebGL 指纹：优先取显卡型号（UNMASKED_RENDERER），再对渲染参数做哈希 */
function webglInfo(): { hash: string; gpu: string } {
  try {
    const canvas = document.createElement('canvas')
    const gl = (canvas.getContext('webgl') || canvas.getContext('experimental-webgl')) as WebGLRenderingContext | null
    if (!gl) {
      return { hash: '', gpu: '' }
    }
    const dbg = gl.getExtension('WEBGL_debug_renderer_info')
    const gpu = dbg ? String(gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL)) : ''
    const vendor = dbg ? String(gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL)) : ''
    const version = String(gl.getParameter(gl.VERSION) || '')
    const hash = cyrb53(`${vendor}|${gpu}|${version}`)
    return { hash, gpu }
  } catch {
    return { hash: '', gpu: '' }
  }
}

/** 字体指纹：探测若干常见字体的测量宽度，差异即为「装了哪些字体」 */
function fontsHash(): string {
  try {
    const canvas = document.createElement('canvas')
    const ctx = canvas.getContext('2d')
    if (!ctx) {
      return ''
    }
    const fonts = [
      'Arial', 'Courier New', 'Times New Roman', 'Helvetica', 'Georgia', 'Verdana',
      'Microsoft YaHei', 'SimSun', 'SimHei', 'KaiTi', 'Meiryo', 'Malgun Gothic',
    ]
    const sample = 'mmmmmmmmmmlli0123456789中文'
    const signature = fonts
      .map((font) => {
        ctx.font = `14px "${font}", monospace`
        return `${font}:${Math.round(ctx.measureText(sample).width)}`
      })
      .join('|')
    return cyrb53(signature)
  } catch {
    return ''
  }
}

interface NavigatorWithHints extends Navigator {
  deviceMemory?: number
  userAgentData?: { platform?: string }
}

/** 采集一次完整画像（字段与后端 ClientProfile::sanitize 对齐） */
function collectProfile(): Record<string, unknown> {
  const nav = navigator as NavigatorWithHints
  const wg = webglInfo()
  const lang = (navigator.languages && navigator.languages[0]) || navigator.language || ''

  return {
    tz: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
    langs: Array.isArray(navigator.languages) && navigator.languages.length ? [...navigator.languages] : [lang],
    platform: nav.userAgentData?.platform || navigator.platform || '',
    ua: navigator.userAgent || '',
    screen_w: window.screen?.width || 0,
    screen_h: window.screen?.height || 0,
    dpr: Math.round((window.devicePixelRatio || 1) * 100) / 100,
    color_depth: window.screen?.colorDepth || 0,
    hardware_concurrency: navigator.hardwareConcurrency || 0,
    device_memory: nav.deviceMemory || 0,
    touch: navigator.maxTouchPoints || 0,
    color_scheme:
      typeof window.matchMedia === 'function' && window.matchMedia('(prefers-color-scheme: dark)').matches
        ? 'dark'
        : 'light',
    webdriver: (navigator as Navigator & { webdriver?: boolean }).webdriver === true,
    gpu: wg.gpu,
    webgl_hash: wg.hash,
    canvas_hash: canvasHash(),
    fonts_hash: fontsHash(),
  }
}

/**
 * 取 `X-Client-Profile` 请求头值（base64 JSON）；采集失败返回空串。
 *
 * 模块级缓存：同一页面会话内只计算一次，之后所有请求复用同一份画像。
 */
export function getClientProfileHeader(): string {
  if (cachedHeader !== null) {
    return cachedHeader
  }
  try {
    cachedHeader = toBase64(JSON.stringify(collectProfile()))
  } catch {
    cachedHeader = ''
  }
  return cachedHeader
}
