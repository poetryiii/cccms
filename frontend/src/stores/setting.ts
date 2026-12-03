import { defineStore } from 'pinia'
import { computed, reactive, watch } from 'vue'
import {
  applyTheme,
  resolveMode,
  type HeaderStyle,
  type PageTransition,
  type SidebarTone,
  type TabStyle,
  type TabsView,
  type ThemeConfig,
  type ThemeMode,
} from '@/utils/theme'
import type { AppUiDefaults } from '@/api/config'

const STORAGE_KEY = 'cccms_theme'

/** 留白旧默认值的一次性迁移标记：打过之后用户再选 16 也能正常保存 */
const PADDING_MIGRATED_KEY = 'cccms_theme_padding_migrated'

function readFlag(key: string): string | null {
  try {
    return localStorage.getItem(key)
  } catch {
    // 隐私模式下 storage 会被禁：当作没打过标记，迁移结果由调用方兜住
    return null
  }
}

/** 兜底默认主题 */
export const DEFAULT_THEME: ThemeConfig = {
  mode: 'auto',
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
  contentPadding: 10,
  tabsView: 'show',
  tabStyle: 'default',
}

function loadConfig(): ThemeConfig {
  try {
    const raw = localStorage.getItem(STORAGE_KEY)
    if (!raw) {
      return { ...DEFAULT_THEME }
    }
    const config = { ...DEFAULT_THEME, ...(JSON.parse(raw) as Partial<ThemeConfig>) }
    // 旧版本的「跟随后台」档已移除：存量配置一律按「显示」处理，
    // 否则抽屉里的段控会拿到一个不在候选里的值，三个按钮全不选中。
    if ((config.tabsView as string) === 'auto') {
      config.tabsView = 'show'
    }
    // 留白默认值从 16 改成 10：老版本只要改过任何一项主题设置就会把 16 一起存下来，
    // 所以「仍等于旧默认值」的视为没动过，跟着新默认值走。
    // 迁移只做一次（落标记），否则用户在新版本里明确选 16 也会在下次刷新时被改回 10。
    if (config.contentPadding === 16 && readFlag(PADDING_MIGRATED_KEY) === null) {
      config.contentPadding = DEFAULT_THEME.contentPadding
    }
    try {
      localStorage.setItem(PADDING_MIGRATED_KEY, '1')
    } catch {
      // storage 被禁时标记写不进去：下次仍按「旧默认值」处理，不影响本次结果
    }
    return config
  } catch {
    return { ...DEFAULT_THEME }
  }
}

function hasLocalPref(): boolean {
  try {
    return localStorage.getItem(STORAGE_KEY) !== null
  } catch {
    return false
  }
}

function normalizeMode(mode: string): ThemeMode {
  return mode === 'dark' || mode === 'auto' ? mode : 'light'
}

let systemWatched = false
/** 应用后台默认值时不写本地存储：只有用户自己改过才算「偏好」 */
let suppressPersist = false

export const useSettingStore = defineStore('setting', () => {
  const theme = reactive<ThemeConfig>(loadConfig())

  /** 当前是否暗色（auto 时按系统偏好实时判断） */
  const isDark = computed(() => resolveMode(theme.mode) === 'dark')

  /** 本机是否存过用户自己的主题偏好 */
  const hasOwnPref = computed(() => hasLocalPref())

  function apply(): void {
    applyTheme(theme)
  }

  function persist(): void {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(theme))
    } catch {
      // localStorage 不可用时忽略（隐私模式等）
    }
  }

  function setMode(mode: ThemeMode): void {
    theme.mode = mode
  }

  /** 在亮色 / 暗色之间切换（auto 视为当前实际效果的反面） */
  function toggleDark(): void {
    theme.mode = isDark.value ? 'light' : 'dark'
  }

  function setPrimary(color: string): void {
    theme.primary = color
  }

  function setRadius(radius: number): void {
    theme.radius = radius
  }

  function setContainerWidth(width: number): void {
    theme.containerWidth = width
  }

  function setSidebarCollapsed(value: boolean): void {
    theme.sidebarCollapsed = value
  }

  function setSidebar(tone: SidebarTone): void {
    theme.sidebar = tone
  }

  function setReduceMotion(value: boolean): void {
    theme.reduceMotion = value
  }

  function setGrayscale(value: boolean): void {
    theme.grayscale = value
  }

  function setHeaderStyle(style: HeaderStyle): void {
    theme.headerStyle = style
  }

  function setSideUniqueOpen(value: boolean): void {
    theme.sideUniqueOpen = value
  }

  function setTransition(value: PageTransition): void {
    theme.transition = value
  }

  function setSidebarWidth(width: number): void {
    theme.sidebarWidth = width
  }

  function setHeaderHeight(height: number): void {
    theme.headerHeight = height
  }

  function setContentPadding(padding: number): void {
    theme.contentPadding = padding
  }

  function setTabsView(value: TabsView): void {
    theme.tabsView = value
  }

  function setTabStyle(value: TabStyle): void {
    theme.tabStyle = value
  }

  /**
   * 恢复**代码里的默认外观**（不同于 `resetToSystem` 的「跟随后台下发值」）。
   *
   * 直接整体覆盖成 `DEFAULT_THEME`，包括侧栏折叠状态 —— 手册里叫「恢复默认配置」，
   * 就不该留一半是用户旧值。写回 localStorage 由 `watch(theme)` 自动完成。
   */
  function resetAll(): void {
    Object.assign(theme, DEFAULT_THEME)
  }

  /**
   * 应用后台下发的默认主题（sys_config 的 ui.*）。
   * 仅在本机没有用户偏好时生效，避免覆盖用户自己的选择。
   */
  function applySystemDefaults(ui: AppUiDefaults): void {
    if (hasLocalPref()) {
      return
    }
    suppressPersist = true
    // 后台没配过时跟随系统：与 DEFAULT_THEME.mode 保持一致
    theme.mode = normalizeMode(ui.theme_mode || 'auto')
    if (ui.theme_primary) {
      theme.primary = ui.theme_primary
    }
    theme.containerWidth = Number(ui.container_width) || 0
    suppressPersist = false
    apply()
  }

  /** 清除本机偏好，回到后台下发的默认值 */
  function resetToSystem(ui: AppUiDefaults): void {
    try {
      localStorage.removeItem(STORAGE_KEY)
    } catch {
      // 忽略
    }
    applySystemDefaults(ui)
  }

  /** 应用主题并挂上系统偏好监听（幂等，可重复调用） */
  function init(): void {
    apply()
    if (systemWatched) {
      return
    }
    systemWatched = true
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
      if (theme.mode === 'auto') {
        apply()
      }
    })
  }

  // flush 必须是 sync：`applySystemDefaults()` 里 suppressPersist 是「同步置 true → 改值
  // → 同步复位」，而默认的 pre 刷新要等微任务才执行回调 —— 那时标志已复位，等于每次
  // 应用后台默认值都写了一份本机偏好，`hasLocalPref()` 从此恒真，后台默认主题再也改不动。
  watch(
    theme,
    () => {
      apply()
      if (!suppressPersist) {
        persist()
      }
    },
    { deep: true, flush: 'sync' },
  )

  return {
    theme,
    isDark,
    hasOwnPref,
    init,
    apply,
    setMode,
    toggleDark,
    setPrimary,
    setRadius,
    setContainerWidth,
    setSidebarCollapsed,
    setSidebar,
    setReduceMotion,
    setGrayscale,
    setHeaderStyle,
    setSideUniqueOpen,
    setTransition,
    setSidebarWidth,
    setHeaderHeight,
    setContentPadding,
    setTabsView,
    setTabStyle,
    resetAll,
    applySystemDefaults,
    resetToSystem,
  }
})
