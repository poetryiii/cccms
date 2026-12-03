import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { configUi, type AppSecurityConfig, type AppUiConfig, type AppWatermarkConfig } from '@/api/config'
import { applyDefaultLocale, hasLocalePref } from '@/locales'
import { clampPageSize } from '@/utils/pagination'
import { setPasswordPolicy, type PasswordPolicy } from '@/utils/password'
import { useSettingStore } from './setting'

/**
 * 安全相关公开开关的兜底值（渠道为空 = 登录页不展示找回入口）。
 * 密码策略兜底与后端 `PasswordPolicy` 默认值一致，见 `utils/password.ts`。
 */
const FALLBACK_SECURITY: AppSecurityConfig = {
  reset_channels: [],
  password: { min_length: 5, max_length: 64, strength: 2 },
}

/** 全局水印的兜底值（后台未配置时与后端默认值保持一致，默认关闭） */
const FALLBACK_WATERMARK: AppWatermarkConfig = {
  enabled: false,
  content: '{username}{newline}{time}',
  opacity: 12,
  angle: -22,
  font_size: 14,
  color: '#8c8c8c',
  gap_x: 180,
  gap_y: 140,
}

/** 取不到后台配置时的兜底值（保证界面永远能正常渲染） */
const FALLBACK: AppUiConfig = {
  system: { name: 'CCCMS', logo: '', icp: '', copyright: '', maintenance: false, notice: '' },
  ui: { theme_mode: 'light', theme_primary: '#2b6cff', page_size: 15, tags_view: true, container_width: 0 },
  security: FALLBACK_SECURITY,
  watermark: FALLBACK_WATERMARK,
  locale: 'zh-CN',
  locales: ['zh-CN', 'en-US'],
}

/**
 * 内置 Logo：`frontend/public/logo.png`，构建时随 dist 拷贝到产物根目录。
 *
 * 后台 `system.logo` 留空时用它 —— 所以默认就有 Logo，不必先去配置管理里填 URL。
 *
 * 用**相对路径**（与 index.html 里的 `./logo.png` 同口径）：前端可能被部署在子目录下
 * （例如 `public/dist/` → 访问 /dist/index.html），写死 `/logo.png` 会指向站点根而 404。
 * 相对路径按文档 URL 解析，放根目录（/logo.png）和放子目录（/dist/logo.png）都对。
 */
const DEFAULT_LOGO = './logo.png'

/**
 * 品牌与 UI 默认值（来自 sys_config 的 system.* / ui.* 分组）。
 *
 * 启动时拉一次，用于：系统名称、Logo、备案号、版权、维护公告、
 * 默认主题（新用户）、默认分页条数、多标签页开关、全局水印。
 */
export const useAppStore = defineStore('app', () => {
  const config = ref<AppUiConfig>({
    system: { ...FALLBACK.system },
    ui: { ...FALLBACK.ui },
    security: { ...FALLBACK_SECURITY },
    watermark: { ...FALLBACK_WATERMARK },
    locale: FALLBACK.locale,
    locales: FALLBACK.locales,
  })
  const loaded = ref(false)

  const systemName = computed(() => config.value.system.name || FALLBACK.system.name)
  /** 品牌 Logo：后台 `system.logo` 优先，留空回退内置 Logo（侧边栏 / 登录页共用） */
  const logo = computed(() => config.value.system.logo || DEFAULT_LOGO)
  const icp = computed(() => config.value.system.icp)
  const copyright = computed(() => config.value.system.copyright)
  const maintenance = computed(() => config.value.system.maintenance === true)
  const notice = computed(() => config.value.system.notice || '系统维护中，请稍后访问')

  /** 默认每页条数：后台可配，但必须收进后端 `PageInput::MAX_LIMIT` 以内（见 utils/pagination） */
  const pageSize = computed(() => clampPageSize(config.value.ui.page_size, FALLBACK.ui.page_size))
  const tagsView = computed(() => config.value.ui.tags_view !== false)

  /** 可用找回渠道：为空时登录页不展示「忘记密码」入口（后端 security.reset_channel=off） */
  const resetChannels = computed<string[]>(() => config.value.security?.reset_channels ?? [])

  /**
   * 密码形状规则（后台「安全」分组）：给界面上的提示语用（占位符 / 规则说明）。
   * 真正拦截仍由 `checkPassword()` + 后端 `PasswordPolicy` 负责。
   */
  const passwordPolicy = computed<PasswordPolicy>(
    () => config.value.security?.password ?? (FALLBACK_SECURITY.password as PasswordPolicy),
  )

  /** 全局水印参数（后台「配置管理 → 水印」） */
  const watermark = computed<AppWatermarkConfig>(() => config.value.watermark ?? FALLBACK_WATERMARK)

  async function load(): Promise<void> {
    try {
      const res = await configUi()
      if (res) {
        config.value = {
          system: { ...FALLBACK.system, ...(res.system ?? {}) },
          ui: { ...FALLBACK.ui, ...(res.ui ?? {}) },
          security: { ...FALLBACK_SECURITY, ...(res.security ?? {}) },
          watermark: { ...FALLBACK_WATERMARK, ...(res.watermark ?? {}) },
          locale: res.locale || FALLBACK.locale,
          locales: res.locales?.length ? res.locales : FALLBACK.locales,
        }
        // 密码长度 / 字符类别阈值由后台决定：写进 `utils/password.ts`，
        // 之后各处的即时校验（校验器是懒执行的）自然读到新值。
        setPasswordPolicy(config.value.security?.password)
      }
    } catch {
      // 拿不到后台配置就用兜底值，绝不阻塞启动
    } finally {
      loaded.value = true
      // 首次访问（本机无偏好）时，把后台下发的主题与默认语言作为默认值
      useSettingStore().applySystemDefaults(config.value.ui)
      if (!hasLocalePref() && config.value.locale) {
        // 非中文的语言包是动态 chunk：这里 await 一下，`load()` 的调用方（main.ts）
        // 本来就在等它，多等一次语言包请求不会额外推迟挂载
        await applyDefaultLocale(config.value.locale)
      }
    }
  }

  return {
    config,
    loaded,
    systemName,
    logo,
    icp,
    copyright,
    maintenance,
    notice,
    pageSize,
    tagsView,
    resetChannels,
    passwordPolicy,
    watermark,
    load,
  }
})
