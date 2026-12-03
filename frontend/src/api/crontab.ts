import { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

export interface CrontabRow {
  id: number
  name: string
  /** 任务分组（仅用于归类与筛选） */
  group_name: string
  expression: string
  target: string
  params: unknown
  status: number
  /** skip = 上次未结束则跳过 · allow = 允许并发 */
  overlap: 'skip' | 'allow'
  /**
   * 1 = 长任务：调度进程只投递作业，执行体在 `job_queue` 里（日志来源 `queue`）。
   * 0 = 在调度 tick 内同步执行（默认）。
   */
  long_running: number
  /** 超时秒数，0 = 不限 */
  timeout: number
  retry_times: number
  retry_interval: number
  /** 运行时：是否运行中 */
  running?: number
  remark: string
  last_run_time: string | null
  next_run_time: string | null
}

export interface CrontabLogRow {
  id: number
  run_time: string
  /** 1 成功 · 0 失败 · 2 跳过 · 3 超时释放 */
  status: number
  /** cron / retry / manual / timeout */
  source: string
  cost: number
  output: string
}

export interface TaskTarget {
  class: string
  label: string
}

export interface RunResult {
  status: number
  output: string
  cost: number
}

export function crontabList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult<CrontabRow>>('/crontab', params, config)
}

export function crontabTargets() {
  return http.get<TaskTarget[]>('/crontab/targets')
}

export function crontabSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/crontab', data)
}

export function crontabUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<null>(`/crontab/${id}`, data)
}

export function crontabDelete(id: number) {
  return http.del<null>(`/crontab/${id}`)
}

/** 立即执行一次（不看 cron 表达式，跑完写任务日志） */
export function crontabRun(id: number) {
  return http.post<RunResult>('/crontab/actions/run', { id })
}

export function crontabLogs(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult<CrontabLogRow>>('/crontab/logs', params, config)
}
