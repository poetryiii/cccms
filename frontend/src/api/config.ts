import { setPasswordPolicy, type PasswordPolicy } from '@/utils/password'
import { http } from './request'

/** 支持的控件类型，与 sys_config.type 一一对应（password = 敏感项，后端加密存储、读取时脱敏） */
export type ConfigType =
  | 'input'
  | 'switch'
  | 'select'
  | 'input-number'
  | 'textarea'
  | 'radio'
  | 'password'
  /** 颜色（十六进制），前端渲染颜色选择器 */
  | 'color'

export interface ConfigOption {
  label: string
  value: string | number | boolean
}

export interface ConfigItem {
  id: number
  /** 配置键，如 system.name */
  name: string
  title: string
  type: ConfigType
  value: string | null
  /** select / radio 的候选值，后端按 JSON 返回 */
  options: ConfigOption[] | string | null
  /** 仅 type=password 返回：敏感项是否已配置过（密文本身不下发） */
  has_value?: boolean
  /** 分组原始值：用于 `?group=` 过滤，不可用于展示 */
  group: string
  /** 分组展示名（后端按请求语言翻译下发）：仅用于展示，缺失时回退 group */
  group_label?: string
  /** 所属插件（'' = 系统级）；配置页按它分 Tab */
  plugin: string
  /** 仅平台超管可改（1 = 是）；非超管保存时后端会整批拒绝 */
  admin_only: number
  sort: number
  status: number
  remark: string

  /* ---- 版本回滚 ---- */
  /** 是否有可回滚的上一版 */
  can_rollback?: boolean
  /** 配置版本号（每次保存 / 回滚 +1） */
  version?: number
}

/* ---------- 前端初始化用的公开配置（GET /config/ui） ---------- */

export interface AppSystemConfig {
  name: string
  logo: string
  icp: string
  copyright: string
  maintenance: boolean
  notice: string
}

export interface AppUiDefaults {
  theme_mode: string
  theme_primary: string
  page_size: number
  tags_view: boolean
  container_width: number
}

export interface AppSecurityConfig {
  /** 找回密码可用渠道（email / sms；空数组 = 未开启找回入口） */
  reset_channels: string[]
  /**
   * 密码形状规则（后台「安全 → 密码最小长度 / 最大长度 / 字符类别数」）。
   *
   * 前端只用它做即时提示，最终以后端 `PasswordPolicy` 的校验为准。
   * 旧版后端可能不下发这一项，故可选。
   */
  password?: PasswordPolicy
}

/** 全局水印渲染参数（后台「配置管理 → 水印」） */
export interface AppWatermarkConfig {
  enabled: boolean
  /** 水印内容，支持变量 `{username}` `{user_id}` `{time}` `{newline}` */
  content: string
  /** 不透明度，0-100（%） */
  opacity: number
  /** 倾斜角度（度），负值向左倾斜 */
  angle: number
  /** 字号（px） */
  font_size: number
  /** 颜色（十六进制） */
  color: string
  /** 相邻水印中心的水平间距（px） */
  gap_x: number
  /** 相邻水印中心的垂直间距（px） */
  gap_y: number
}

export interface AppUiConfig {
  system: AppSystemConfig
  ui: AppUiDefaults
  /** 安全相关公开开关（不含任何密钥） */
  security?: AppSecurityConfig
  /** 全局水印参数 */
  watermark?: AppWatermarkConfig
  /** 后台默认语言（本机无语言偏好时应用） */
  locale?: string
  /** 后端支持的可用语言列表 */
  locales?: string[]
}

/** 不传 group 则返回全部配置 */
export function configList(group = '') {
  return http.get<ConfigItem[]>('/config', group ? { group } : {})
}

/** 品牌信息与 UI 默认值（无需登录） */
export function configUi() {
  return http.get<AppUiConfig>('/config/ui')
}

/**
 * 重新拉一次公开配置里的密码策略。
 *
 * 前端的即时校验（`utils/password.ts`）用的是后台下发的阈值，保存配置后必须刷一次，
 * 否则本次会话仍按旧阈值提示，会出现「前端提示 6 位、后端允许 5 位」这类不一致。
 */
export async function refreshPasswordPolicy(): Promise<void> {
  try {
    const res = await configUi()
    setPasswordPolicy(res?.security?.password)
  } catch {
    // 拿不到就沿用当前阈值：后端仍是权威，不影响保存结果
  }
}

/** 只提交发生变更的配置项（配置是单例资源，所以是 PATCH） */
export async function configSave(data: Record<string, unknown>) {
  const res = await http.patch<{ updated: number }>('/config', data)
  if (Object.keys(data).some((key) => key.startsWith('security.password_'))) {
    await refreshPasswordPolicy()
  }
  return res
}

/* ---------- 版本回滚 ---------- */

/** 回滚上一版 */
export function configRollback(name: string) {
  return http.post<ConfigItem>('/config/actions/rollback', { name })
}
