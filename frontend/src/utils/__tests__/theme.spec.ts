import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { applyHeaderStyle, applySidebar, applyTheme, type ThemeConfig } from '../theme'

/**
 * 主题运行时的属性开关。
 *
 * `applySidebar` / `applyHeaderStyle` 的模式一致：**写 `data-*` 属性，默认档直接摘掉属性**。
 * 摘属性这一步是重点 —— 一旦写成「默认档也 setAttribute('')」，CSS 里就得多维护一份
 * 「等于 :root 默认值」的覆盖块，迟早和 tokens.css 走岔。
 */
function baseConfig(overrides: Partial<ThemeConfig> = {}): ThemeConfig {
  return {
    mode: 'light',
    primary: '#2b6cff',
    radius: 10,
    containerWidth: 0,
    sidebarCollapsed: false,
    sidebar: 'auto',
    reduceMotion: false,
    grayscale: false,
    headerStyle: 'plain',
    sideUniqueOpen: true,
    transition: 'fade-slide',
    sidebarWidth: 230,
    headerHeight: 56,
    contentPadding: 16,
    tabsView: 'show',
    tabStyle: 'default',
    ...overrides,
  }
}

beforeAll(() => {
  // jsdom 不实现 matchMedia（resolveMode 在 auto 时要用），也不保证有 rAF（withoutTransition 要用）
  Object.defineProperty(window, 'matchMedia', {
    writable: true,
    value: (query: string) => ({
      matches: false,
      media: query,
      onchange: null,
      addEventListener: () => {},
      removeEventListener: () => {},
      addListener: () => {},
      removeListener: () => {},
      dispatchEvent: () => false,
    }),
  })
  if (typeof window.requestAnimationFrame !== 'function') {
    window.requestAnimationFrame = (cb: FrameRequestCallback) => {
      setTimeout(() => cb(0), 0)
      return 0
    }
  }
})

afterEach(() => {
  const el = document.documentElement
  el.removeAttribute('data-header')
  el.removeAttribute('data-sidebar')
  el.className = ''
})

describe('顶栏风格', () => {
  it('flush / float 写属性，plain 摘掉属性（默认档不留痕迹）', () => {
    const el = document.documentElement

    applyHeaderStyle('flush')
    expect(el.getAttribute('data-header')).toBe('flush')

    applyHeaderStyle('float')
    expect(el.getAttribute('data-header')).toBe('float')

    applyHeaderStyle('plain')
    expect(el.hasAttribute('data-header')).toBe(false)
  })
})

describe('applyTheme', () => {
  it('默认配置不写任何风格属性（现状视觉）', () => {
    applyTheme(baseConfig())

    const el = document.documentElement
    expect(el.hasAttribute('data-header')).toBe(false)
    expect(el.hasAttribute('data-sidebar')).toBe(false)
    expect(el.classList.contains('dark')).toBe(false)
  })

  it('切换到浮层 + 深色侧栏时属性齐备，且能切回来', () => {
    applyTheme(baseConfig({ headerStyle: 'float', sidebar: 'dark' }))

    const el = document.documentElement
    expect(el.getAttribute('data-header')).toBe('float')
    expect(el.getAttribute('data-sidebar')).toBe('dark')

    applyTheme(baseConfig())
    expect(el.hasAttribute('data-header')).toBe(false)
    expect(el.hasAttribute('data-sidebar')).toBe(false)
  })

  it('暗色模式挂 dark 类，reduce-motion / grayscale 同步开关', () => {
    applyTheme(baseConfig({ mode: 'dark', reduceMotion: true, grayscale: true }))

    const el = document.documentElement
    expect(el.classList.contains('dark')).toBe(true)
    expect(el.classList.contains('reduce-motion')).toBe(true)
    expect(el.classList.contains('grayscale')).toBe(true)
  })
})

describe('尺寸令牌', () => {
  it('侧栏宽度 / 顶栏高度 / 内容区留白写进 CSS 变量', () => {
    applyTheme(baseConfig({ sidebarWidth: 260, headerHeight: 64, contentPadding: 24 }))

    const style = document.documentElement.style
    expect(style.getPropertyValue('--art-sidebar-width')).toBe('260px')
    expect(style.getPropertyValue('--art-header-height')).toBe('64px')
    expect(style.getPropertyValue('--art-content-padding')).toBe('24px')
  })

  it('旧配置缺这三项时回落默认值，而不是写出 undefinedpx', () => {
    const legacy: Partial<ThemeConfig> = { ...baseConfig() }
    delete legacy.sidebarWidth
    delete legacy.headerHeight
    delete legacy.contentPadding

    applyTheme(legacy as ThemeConfig)

    const style = document.documentElement.style
    expect(style.getPropertyValue('--art-sidebar-width')).toBe('230px')
    expect(style.getPropertyValue('--art-header-height')).toBe('56px')
    expect(style.getPropertyValue('--art-content-padding')).toBe('10px')
  })
})

describe('applySidebar 与顶栏风格互不影响', () => {
  it('切侧栏配色不会动顶栏属性', () => {
    applyHeaderStyle('float')
    applySidebar('dark')

    const el = document.documentElement
    expect(el.getAttribute('data-header')).toBe('float')
    expect(el.getAttribute('data-sidebar')).toBe('dark')
  })
})
