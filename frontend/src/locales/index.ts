import { ref } from 'vue'
import { createI18n } from 'vue-i18n'
import zhCN from './zh-CN'

/** 可用语言项（label 用于语言切换入口展示） */
export interface LocaleOption {
  label: string
  value: string
}

/** 受支持的语言字面量（与语言包、Element Plus 语言映射保持一致） */
export type AppLocale = 'zh-CN' | 'en-US'

export const DEFAULT_LOCALE: AppLocale = 'zh-CN'

/** localStorage key：与主题偏好一样，语言偏好只存本机 */
export const LOCALE_STORAGE_KEY = 'cccms_locale'

export const SUPPORTED_LOCALES: LocaleOption[] = [
  { label: '简体中文', value: 'zh-CN' },
  { label: 'English', value: 'en-US' },
]

/**
 * 把任意输入归一化到受支持的语言：
 * 命中则原样返回，`zh` / `en` 这类简写按前缀匹配，其余回落到默认语言。
 */
function normalizeLocale(locale: string | null | undefined): AppLocale {
  if (!locale) {
    return DEFAULT_LOCALE
  }
  const lower = locale.trim().toLowerCase()
  if (lower === '') {
    return DEFAULT_LOCALE
  }
  const exact = SUPPORTED_LOCALES.find((item) => item.value.toLowerCase() === lower)
  if (exact) {
    return exact.value as AppLocale
  }
  const prefix = SUPPORTED_LOCALES.find((item) => item.value.toLowerCase().startsWith(lower))
  return (prefix?.value as AppLocale | undefined) ?? DEFAULT_LOCALE
}

/** 读取本机语言偏好（localStorage 不可用时回落默认语言） */
export function getLocale(): AppLocale {
  try {
    return normalizeLocale(localStorage.getItem(LOCALE_STORAGE_KEY))
  } catch {
    return DEFAULT_LOCALE
  }
}

/**
 * 非默认语言的**动态**加载器。
 *
 * 为什么只有 `en-US` 走 `import()`：`zh-CN` 是默认语言、也是 `fallbackLocale`，
 * 首屏必然要用到（挂载前就得有文案，否则页面会闪 key 路径），把它留在入口 chunk 里
 * 反而省掉一次「入口 → 语言包」的串行往返；`en-US` 只有切到英文时才需要，
 * 做成动态 chunk 后中文用户的入口包就只带一份语言包。
 *
 * 聚合入口（`zh-CN/index.ts`）内部是 `import.meta.glob(..., { eager: true })`，
 * 因此整份语言包会被 Rollup 归到同一个异步 chunk，不会碎成几十个请求。
 */
const lazyLocaleLoaders: Partial<Record<AppLocale, () => Promise<{ default: typeof zhCN }>>> = {
  'en-US': () => import('./en-US'),
}

/** 已注入 i18n 实例的语言：语言包一旦加载就不再请求第二次 */
const loadedLocales = new Set<AppLocale>([DEFAULT_LOCALE])

/**
 * 确保某语言的文案已注入 i18n（幂等，必须在渲染该语言之前 `await`）。
 *
 * 为什么不能「先切语言、包慢慢加载」：`te()` 在语言包缺失时返回 `false`，
 * `translateTitle()` / `dictLabel()` 会静默回退成原始 key，而它们的结果会被
 * 缓存进标签页、文件名等地方，补加载也无法回滚。
 */
export async function ensureLocaleMessages(locale: AppLocale): Promise<void> {
  if (loadedLocales.has(locale)) {
    return
  }
  const loader = lazyLocaleLoaders[locale]
  if (!loader) {
    return
  }
  const mod = await loader()
  i18n.global.setLocaleMessage(locale, mod.default)
  loadedLocales.add(locale)
}

/*
 * 语言包的初始集合：默认语言带全量文案，`en-US` 先留空、运行时用
 * `setLocaleMessage()` 注入（见 `ensureLocaleMessages`）。
 *
 * 为什么不干脆不写 `en-US` 这个 key：`createI18n` 会用 `messages` 的 key 反推
 * `locale` 的类型，缺了 `en-US` 会把 `locale` 窄化成字面量 `'zh-CN'`，切语言时报类型错。
 * 留一个空对象也让「英文包还没加载」时回落到 `fallbackLocale`（中文），而不是显示 key 路径。
 */
const emptyEnUS = {} as typeof zhCN

export const i18n = createI18n({
  // Composition API 模式：locale 才是响应式 ref，切换语言无需刷新页面
  legacy: false,
  globalInjection: true,
  locale: getLocale(),
  fallbackLocale: DEFAULT_LOCALE,
  messages: {
    'zh-CN': zhCN,
    'en-US': emptyEnUS,
  },
})

/**
 * 当前语言的响应式镜像。
 *
 * 供非组件上下文（如 Element Plus 的 ElConfigProvider、axios 请求头）读取；
 * `i18n.global.locale` 本身也是响应式的，这里额外暴露一个 ref 是为了避免
 * 在这些场景里依赖 vue-i18n 的内部类型。
 */
export const currentLocale = ref(getLocale())

/** 非组件上下文使用的翻译函数（组件内优先用 useI18n 以自动追踪响应式） */
export function t(key: string, named?: Record<string, unknown>): string {
  const translate = i18n.global.t as unknown as (key: string, named?: Record<string, unknown>) => string
  return translate(key, named)
}

/** 本机是否存过用户自己的语言偏好 */
export function hasLocalePref(): boolean {
  try {
    return localStorage.getItem(LOCALE_STORAGE_KEY) !== null
  } catch {
    return false
  }
}

/**
 * 应用一个语言（不写本地存储）。
 *
 * 供 app store 在启动时应用「后台下发的默认语言」：只有用户没存过本机偏好时才调用，
 * 因此不需要（也不应该）写 localStorage —— 否则会把后台默认值误当成用户偏好。
 */
export async function applyDefaultLocale(locale: string): Promise<void> {
  const next = normalizeLocale(locale)
  // 先等语言包就绪再切：反过来的话，切换瞬间渲染出的组件会拿到缺失的 key
  await ensureLocaleMessages(next)
  i18n.global.locale.value = next
  currentLocale.value = next
  document.documentElement.setAttribute('lang', next)
}

/**
 * 切换语言：更新 i18n 实例 + 响应式镜像 + 持久化 + 同步 <html lang>。
 *
 * 即时生效：`currentLocale` 变化会驱动 ElConfigProvider 重新下发语言包，
 * 日期选择器 / 分页等 Element Plus 内置文案随之切换，无需刷新页面。
 *
 * 异步是因为**非默认语言的语言包是动态 chunk**（见 `lazyLocaleLoaders`）：
 * 调用方必须 `await`，否则紧随其后的「按语言重取菜单 / 重设标题」会拿到旧语言。
 */
export async function setLocale(locale: string): Promise<void> {
  await applyDefaultLocale(locale)
  try {
    localStorage.setItem(LOCALE_STORAGE_KEY, currentLocale.value)
  } catch {
    // localStorage 不可用时仅本次会话生效
  }
}
