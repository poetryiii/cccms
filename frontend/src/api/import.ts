import { downloadFile, http } from './request'

/**
 * 统一导入（序号 48）：模板下载 → 上传校验 → 异步执行 → 结果下载。
 *
 * 四步里只有「执行」是写操作，其余三步都是读（校验不写库，只是把文件落盘换一个令牌）。
 * 令牌由校验接口返回，执行时带上即可 —— 用户改完表格重传会拿到新令牌，
 * 避免「用旧文件的令牌导入了新内容」这种对不上的情况。
 */

/** 单行错误：行号是文件里的真实行号（表头是第 1 行） */
export interface ImportRowError {
  row: number
  column: string
  label: string
  value: string
  message: string
}

/** 校验结果 */
export interface ImportValidateResult {
  /** 上传令牌：执行时必须带上 */
  token: string
  type: string
  /** 数据行数（不含表头，已跳过整行空白） */
  total: number
  /** 通过校验、可以执行的行数 */
  valid: number
  /** 校验不通过的行数 */
  invalid: number
  /** 错误明细：接口最多回 100 条，全量在结果报告里 */
  errors: ImportRowError[]
  /** true = 错误多于接口返回条数 */
  truncated: boolean
}

/** 执行汇总（作业跑完后写入结果归档） */
export interface ImportSummary {
  type: string
  total: number
  valid: number
  success: number
  skip: number
  rejected: number
  failed: number
  errors: number
  finished_at: string
}

export type ImportState = 'pending' | 'running' | 'done' | 'retry' | 'dead'

export interface ImportStatusResult {
  id: number
  state: ImportState
  attempts: number
  max_attempts: number
  /** 作业级错误（整批失败时才非空；行级错误在报告里） */
  error: string
  create_time: string
  /** 未跑完时为 null */
  summary: ImportSummary | null
  /** 报告是否已生成 */
  has_report: boolean
}

/** 下载模板（表头 + 示例行） */
export function importTemplate(type: string, fallbackName = 'import-template.csv') {
  return downloadFile('/import/actions/template', { type }, fallbackName)
}

/**
 * 上传校验。
 *
 * 用 FormData 而不是 JSON：文件走 multipart，`type` 作为普通字段一并提交
 * （后端从 `$request->post('type')` 读）。
 */
export function importValidate(type: string, file: File, onProgress?: (percent: number) => void) {
  const form = new FormData()
  form.append('type', type)
  form.append('file', file)

  return http.post<ImportValidateResult>('/import/actions/validate', form, {
    // 上传大文件时别被全局 15s 超时掐断
    timeout: 0,
    onUploadProgress: (event) => {
      if (onProgress && event.total) {
        onProgress(Math.round((event.loaded / event.total) * 100))
      }
    },
  })
}

/** 发起导入：投递异步作业，返回作业 ID */
export function importExecute(type: string, token: string) {
  return http.post<{ id: number }>('/import/actions/execute', { type, token })
}

/** 任务状态（前端轮询它） */
export function importStatus(id: number) {
  return http.get<ImportStatusResult>('/import/task/status', { id })
}

/** 下载结果报告（失败行的行号、列、值与原因） */
export function importDownload(id: number, fallbackName = 'import-result.csv') {
  return downloadFile('/import/task/download', { id }, fallbackName)
}
