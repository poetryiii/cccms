import { downloadFile, http } from './request'

/** 导出任务状态：0待处理 1处理中 2完成 3失败 4已过期 */
export type ExportTaskStatus = 0 | 1 | 2 | 3 | 4

export interface ExportTaskRow {
  id: number
  type: string
  status: ExportTaskStatus
  total_rows: number
  file_name: string
  error: string
  create_time: string
}

/** 我的导出任务列表（最新在前） */
export function exportTaskList() {
  return http.get<ExportTaskRow[]>('/export/task/list')
}

/** 下载导出归档文件 */
export function exportTaskDownload(id: number) {
  return downloadFile('/export/task/download', { id })
}

/**
 * 重试失败的导出任务：用原筛选参数重新入队。
 *
 * 返回**新任务 id** —— 原任务保留在列表里（连带错误信息），重试成功后列表会多一条待处理。
 */
export function exportTaskRetry(id: number) {
  return http.post<{ id: number }>('/export/task/retry', { id })
}
