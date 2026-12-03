/**
 * 主题运行时：把用户的主题配置写进 CSS 变量。
 *
 * 为什么主色要算一遍：Element Plus 的 `--el-color-primary-light-3/5/7/8/9`
 * 与 `dark-2` 是**编译期**由主色派生出来的，运行时改主色不会自动更新，
 * 所以这里自己按「与背景色混合」重新推导。
 */

export type ThemeMode = 'light' | 'dark' | 'auto'

/**
 * 顶栏风格。
 *
 * - `plain`：标准 —— 卡片底色 + 1px 下边框（历史视觉）
 * - `flush`：通栏 —— 取内容区底色、去掉分隔线，顶栏与内容连成一片
 * - `float`：浮层 —— 卡片底色 + 无边框 + 一道投影，顶栏像浮在画布上
 *
 * 三档只改颜色 / 边框 / 阴影，**不动高度、内边距与 DOM 结构**，
 * 所以切换时不会引起任何页面重排。
 */
export type HeaderStyle = 'plain' | 'flush' | 'float'

/** 页签栏显隐：只由用户本地决定（不再跟随后台 `ui.tags_view`），默认显示 */
export type TabsView = 'show' | 'hide'

/**
 * 页签风格。
 *
 * - `default`：现状（浅色底填充，选中项主色描边）
 * - `card`：每个页签都是独立卡片（底色 + 边框），选中项白底浮起
 * - `dot`：极简，选中项只用一个主色圆点 + 加粗文字，不铺底色
 */
export type TabStyle = 'default' | 'card' | 'dot'

/**
 * 页面切换动画。
 *
 * `fade-slide` 是历史默认（淡入 + 轻微上移）；`none` 只影响观感 ——
 * `<Transition>` 仍然存在（`mode="out-in"` 决定了页面不会同时挂两份），只是没有过渡帧。
 */
export type PageTransition = 'fade-slide' | 'fade' | 'none'

export interface ThemeConfig {
  /** 亮色 / 暗色 / 跟随系统 */
  mode: ThemeMode
  /** 品牌主色（hex） */
  primary: string
  /** 基础圆角（px） */
  radius: number
  /** 内容区最大宽度（px），0 表示占满 */
  containerWidth: number
  /**
   * 侧栏是否收起。
   *
   * 与其余几项一起存在本机：收起侧栏是用户的**长期偏好**而不是一次性操作，
   * 刷新后又展开会让人每次都要重新收一遍。
   */
  sidebarCollapsed: boolean
  /** 侧栏配色：跟随明暗 / 强制浅色 / 强制深色 */
  sidebar: SidebarTone
  /** 减少动效（远程桌面、低配电脑、投屏场景下侧栏过渡与路由淡入会掉帧） */
  reduceMotion: boolean
  /** 灰度显示（演示 / 截屏；注意色弱要做的是灰度，不是反色） */
  grayscale: boolean
  /** 顶栏风格，见 `HeaderStyle` */
  headerStyle: HeaderStyle
  /** 侧栏风琴效果：展开一个目录时自动收起其它目录 */
  sideUniqueOpen: boolean
  /** 页面切换动画，见 `PageTransition` */
  transition: PageTransition
  /** 侧栏展开宽度（px），收起态固定 64px */
  sidebarWidth: number
  /** 顶栏高度（px） */
  headerHeight: number
  /** 内容区内边距（px） */
  contentPadding: number
  /** 页签栏显隐，见 `TabsView` */
  tabsView: TabsView
  /** 页签风格，见 `TabStyle` */
  tabStyle: TabStyle
}

/** 侧栏配色档位 */
export type SidebarTone = 'auto' | 'light' | 'dark'

export interface PresetColor {
  name: string
  value: string
}

/** 预设主色 */
export const PRESET_COLORS: PresetColor[] = [
  { name: '拂晓蓝', value: '#2b6cff' },
  { name: '极客蓝', value: '#1677ff' },
  { name: '明青', value: '#13c2c2' },
  { name: '极光绿', value: '#21c26b' },
  { name: '日暮黄', value: '#faad14' },
  { name: '火山橙', value: '#fa541c' },
  { name: '薄暮红', value: '#f4524d' },
]

/** 暗色模式下用于混合的底色，与 tokens.css 的 --art-body-bg 保持一致 */
const DARK_BASE = '#14161c'

/** Element Plus 的浅色阶：变量名 → 与背景混合的比例 */
const LIGHT_STEPS: Array<[string, number]> = [
  ['--el-color-primary-light-3', 0.3],
  ['--el-color-primary-light-5', 0.5],
  ['--el-color-primary-light-7', 0.7],
  ['--el-color-primary-light-8', 0.8],
  ['--el-color-primary-light-9', 0.9],
]

function hexToRgb(hex: string): [number, number, number] {
  const value = hex.replace('#', '').trim()
  const full =
    value.length === 3
      ? value
          .split('')
          .map((c) => c + c)
          .join('')
      : value.padEnd(6, '0').slice(0, 6)
  const num = Number.parseInt(full, 16)
  return [(num >> 16) & 255, (num >> 8) & 255, num & 255]
}

function rgbToHex(rgb: [number, number, number]): string {
  return `#${rgb.map((c) => Math.round(c).toString(16).padStart(2, '0')).join('')}`
}

/** 把 color 按 weight 比例向 target 混合（weight 为 target 的占比，0~1） */
export function mixColor(color: string, target: string, weight: number): string {
  const from = hexToRgb(color)
  const to = hexToRgb(target)
  return rgbToHex([
    from[0] + (to[0] - from[0]) * weight,
    from[1] + (to[1] - from[1]) * weight,
    from[2] + (to[2] - from[2]) * weight,
  ])
}

/** 计算最终生效的亮暗（auto 取系统偏好） */
export function resolveMode(mode: ThemeMode): 'light' | 'dark' {
  if (mode !== 'auto') {
    return mode
  }
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
}

/**
 * 应用主色。
 * 亮色模式向白色混合、暗色模式向暗底混合，这样两套背景下的对比度都正常。
 */
export function applyPrimary(color: string, mode: 'light' | 'dark'): void {
  const el = document.documentElement
  const base = mode === 'dark' ? DARK_BASE : '#ffffff'

  el.style.setProperty('--art-primary', color)
  el.style.setProperty('--el-color-primary', color)

  for (const [name, weight] of LIGHT_STEPS) {
    el.style.setProperty(name, mixColor(color, base, weight))
  }

  // dark-2 用于 hover/active：亮色下压暗，暗色下提亮
  el.style.setProperty(
    '--el-color-primary-dark-2',
    mode === 'dark' ? mixColor(color, '#ffffff', 0.2) : mixColor(color, '#000000', 0.2),
  )
}

/** 应用圆角（同时联动 Element Plus 的控件圆角） */
export function applyRadius(radius: number): void {
  const el = document.documentElement
  el.style.setProperty('--art-radius', `${radius}px`)
  el.style.setProperty('--el-border-radius-base', `${radius}px`)
  el.style.setProperty('--el-border-radius-small', `${Math.max(radius - 2, 0)}px`)
}

/** 应用顶栏高度（侧栏与页签条是独立尺寸，不受影响） */
export function applyHeaderHeight(height: number): void {
  document.documentElement.style.setProperty('--art-header-height', `${height}px`)
}

/** 应用侧栏展开宽度（收起态固定读 `--art-sidebar-collapsed-width`，不受影响） */
export function applySidebarWidth(width: number): void {
  document.documentElement.style.setProperty('--art-sidebar-width', `${width}px`)
}

/** 应用内容区四周留白 */
export function applyContentPadding(padding: number): void {
  document.documentElement.style.setProperty('--art-content-padding', `${padding}px`)
}

/** 应用内容区最大宽度 */
export function applyContainerWidth(width: number): void {
  document.documentElement.style.setProperty('--art-container-width', width > 0 ? `${width}px` : '100%')
}

/**
 * 读取 CSS 变量当前值。
 *
 * 图表这类命令式渲染（echarts）拿不到 CSS 变量，必须读出实际颜色再塞进 option。
 * 好处是：主题换主色 / 切明暗后重绘一次就能跟上，不用在 TS 里维护第二套色板。
 */
export function cssVar(name: string, fallback: string): string {
  if (typeof window === 'undefined') {
    return fallback
  }
  const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim()
  return value || fallback
}

/** 切换过程中临时关掉 transition，避免整页颜色渐变动画造成的闪烁 */
function withoutTransition(run: () => void): void {
  const el = document.documentElement
  el.classList.add('theme-transition-off')
  run()
  requestAnimationFrame(() => {
    requestAnimationFrame(() => el.classList.remove('theme-transition-off'))
  })
}

/**
 * 应用侧栏配色。
 *
 * 写 `data-sidebar` 而不是加 class：属性天然是「单选」语义，切档时不会残留上一个值，
 * 也不会和 `.dark` 之类的布局 class 抢命名空间。
 */
export function applySidebar(tone: SidebarTone): void {
  const el = document.documentElement
  if (tone === 'auto') {
    // 跟随明暗：不写属性，让 `:root` / `html.dark` 的默认值生效（= 现状视觉，零变化）
    el.removeAttribute('data-sidebar')
    return
  }
  el.setAttribute('data-sidebar', tone)
}

/**
 * 应用顶栏风格。
 *
 * 与 `applySidebar` 同一套做法：写 `data-*` 属性而不是加 class ——
 * 属性天然单值，切档不会残留上一档；`plain` 是历史视觉，直接摘掉属性即可，
 * 不需要在 CSS 里再写一份「等于 :root 默认值」的覆盖。
 */
export function applyHeaderStyle(style: HeaderStyle): void {
  const el = document.documentElement
  if (style === 'flush' || style === 'float') {
    el.setAttribute('data-header', style)
    return
  }
  el.removeAttribute('data-header')
}

/** 一次性应用整套主题 */
export function applyTheme(config: ThemeConfig): void {
  withoutTransition(() => {
    const mode = resolveMode(config.mode)
    const el = document.documentElement
    el.classList.toggle('dark', mode === 'dark')
    el.classList.toggle('reduce-motion', config.reduceMotion === true)
    el.classList.toggle('grayscale', config.grayscale === true)
    applySidebar(config.sidebar ?? 'auto')
    applyHeaderStyle(config.headerStyle ?? 'plain')
    applyPrimary(config.primary, mode)
    applyRadius(config.radius)
    applyContainerWidth(config.containerWidth)
    applySidebarWidth(config.sidebarWidth ?? 230)
    applyHeaderHeight(config.headerHeight ?? 56)
    applyContentPadding(config.contentPadding ?? 10)
  })
}
