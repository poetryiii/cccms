import { beforeAll, beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { DEFAULT_THEME, useSettingStore } from '../setting'

/**
 * 主题设置的持久化。
 *
 * 用户报过「改完一刷新就没了」，所以这里把「写盘 → 重建 store（≈刷新）→ 读回」
 * 整条链路固化成用例：只要有人把 `watch` 的 `flush` 改成默认值，或在
 * `applySystemDefaults()` 里漏掉 `hasLocalPref()` 判断，这两条会立刻红。
 */
const STORAGE_KEY = 'cccms_theme'

/** 模拟刷新：换一个全新的 pinia，store 实例会重新走一遍 `loadConfig()` */
function reloadStore() {
  setActivePinia(createPinia())
  return useSettingStore()
}

beforeAll(() => {
  // 默认主题是「系统」：resolveMode 每次都会读 matchMedia，而 jsdom 不实现它。
  // rAF 同理，applyTheme 的 withoutTransition 要用。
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

beforeEach(() => {
  localStorage.clear()
  document.documentElement.className = ''
  document.documentElement.removeAttribute('data-header')
  document.documentElement.removeAttribute('data-sidebar')
  setActivePinia(createPinia())
})

describe('主题设置持久化', () => {
  it('改完立刻落盘，重建 store 后能读回来', () => {
    const store = useSettingStore()
    store.setHeaderStyle('float')
    store.setPrimary('#13c2c2')

    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}')
    expect(saved).toMatchObject({ headerStyle: 'float', primary: '#13c2c2' })

    const reloaded = reloadStore()
    expect(reloaded.theme.headerStyle).toBe('float')
    expect(reloaded.theme.primary).toBe('#13c2c2')
    // 读回来之后 CSS 属性也要跟着生效，否则刷新后看着还是默认样式
    expect(document.documentElement.getAttribute('data-header')).toBe('float')
  })

  it('旧版本存下的配置缺新字段时，用默认值补齐而不是整体丢弃', () => {
    localStorage.setItem(STORAGE_KEY, JSON.stringify({ primary: '#faad14', mode: 'dark' }))

    const store = reloadStore()
    expect(store.theme.primary).toBe('#faad14')
    expect(store.theme.mode).toBe('dark')
    expect(store.theme.headerStyle).toBe(DEFAULT_THEME.headerStyle)
    expect(store.theme.transition).toBe(DEFAULT_THEME.transition)
  })

  it('旧版本的「跟随后台」页签档位按「显示」处理', () => {
    localStorage.setItem(STORAGE_KEY, JSON.stringify({ tabsView: 'auto' }))

    expect(reloadStore().theme.tabsView).toBe('show')
  })

  it('留白迁移只做一次：用户明确选 16 后刷新仍是 16', () => {
    localStorage.setItem(STORAGE_KEY, JSON.stringify({ contentPadding: 16 }))

    // 第一次加载：16 是旧默认值，视为「没动过」，跟随新默认值
    expect(reloadStore().theme.contentPadding).toBe(DEFAULT_THEME.contentPadding)

    const store = useSettingStore()
    store.setContentPadding(16)
    expect(JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}').contentPadding).toBe(16)

    // 迁移标记已落，重建 store（≈刷新）不再把 16 改回 10
    expect(reloadStore().theme.contentPadding).toBe(16)
  })

  it('没有本机偏好时主题模式是「系统」', () => {
    expect(useSettingStore().theme.mode).toBe('auto')
  })

  it('后台没配过主题模式时也按「系统」处理', () => {
    const store = useSettingStore()
    store.applySystemDefaults({
      theme_mode: '',
      theme_primary: '',
      page_size: 15,
      tags_view: true,
      container_width: 0,
    })

    expect(store.theme.mode).toBe('auto')
  })

  it('本机已有偏好时，后台下发的默认值不会覆盖用户的选择', () => {
    const store = useSettingStore()
    store.setPrimary('#722ed1')

    store.applySystemDefaults({
      theme_mode: 'dark',
      theme_primary: '#ff0000',
      container_width: 1200,
      page_size: 20,
      tags_view: true,
    })

    expect(store.theme.primary).toBe('#722ed1')
    expect(store.theme.mode).not.toBe('dark')
  })
})

describe('恢复默认', () => {
  it('所有项回到 DEFAULT_THEME，并立刻写回本地存储', () => {
    const store = useSettingStore()
    store.setHeaderStyle('float')
    store.setTransition('none')
    store.setSideUniqueOpen(false)
    store.setPrimary('#eb2f96')

    store.resetAll()

    expect(store.theme).toMatchObject(DEFAULT_THEME)
    expect(JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}')).toMatchObject({
      headerStyle: 'plain',
      transition: 'fade-slide',
      sideUniqueOpen: true,
      primary: DEFAULT_THEME.primary,
    })
    expect(document.documentElement.hasAttribute('data-header')).toBe(false)
  })

  it('恢复默认后刷新仍是默认态（缓存值里不会被旧配置污染）', () => {
    useSettingStore().setHeaderStyle('float')
    useSettingStore().resetAll()

    const reloaded = reloadStore()
    expect(reloaded.theme.headerStyle).toBe('plain')
  })
})
