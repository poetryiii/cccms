import { http } from './request'

/**
 * 变更事实（改前 / 改后）：按资源看时间线。
 *
 * 与操作日志的分工：`/log` 答「谁点了什么」，这里答「这条数据被改成了什么」。
 * 只读接口，历史由各业务写操作在服务端落库（`ChangeLog::record()`）。
 */
export type ChangeAction = 'create' | 'update' | 'delete'

/** 一个字段的差异；新建只有 after，删除只有 before */
export interface ChangeField {
  field: string
  before: unknown
  after: unknown
}

export interface ChangeItem {
  id: number
  action: ChangeAction
  /** 资源名快照（改名 / 删除后仍可读） */
  key: string
  /** 变更理由（业务填，可能为空） */
  reason: string
  operator_id: number
  operator_name: string
  /** 可与操作日志互查 */
  trace_id: string
  create_time: string
  fields: ChangeField[]
}

/** 某条资源的变更时间线（最近的在前） */
export function getChangeTimeline(resource: string, id: number, limit = 50) {
  return http.get<ChangeItem[]>('/change-log', { resource, id, limit })
}
