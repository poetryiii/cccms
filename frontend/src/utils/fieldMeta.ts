/**
 * 后端字段元数据的类型契约（序号 63 / 序号 55 的输入层）。
 *
 * 后端 `/generator/columns` 与 `/apidoc/detail` 会下发 `control` / `rules` / `options`
 * （见 `support/FieldMeta.php`），前端按这些类型读取即可。
 *
 * 这里**只留类型**：曾经的 `toFormFields()` / `fallbackControl()` 通用表单构建器
 * 已无调用方（各页面都是手写表单），删除以免与新页面口径分叉。
 */

export type FieldControl =
  | 'input'
  | 'textarea'
  | 'number'
  | 'switch'
  | 'select'
  | 'radio'
  | 'date'
  | 'datetime'
  | 'upload'
  | 'password'
  | 'hidden'

export interface FieldOption {
  value: string | number
  label: string
}

/** 与后端 `FieldMeta::rulesOf()` 一一对应 */
export interface FieldRules {
  required?: boolean
  max_length?: number | null
  min?: number | null
  max?: number | null
  precision?: number | null
  pattern?: 'email' | 'url' | null
}

/** `/generator/columns` 或 `/apidoc/detail` 的字段项（取两者的公共部分） */
export interface FieldMetaInput {
  name: string
  type?: string
  comment?: string
  label?: string
  control?: FieldControl
  editable?: boolean
  options?: FieldOption[]
  rules?: FieldRules
  /** 接口文档里叫 enum，生成器里叫 options —— 两个都收，先到先得 */
  enum?: FieldOption[]
}
