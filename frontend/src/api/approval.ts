import { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

/**
 * 高危操作审批（REST）。
 *
 * 动作段用 `/actions/`：审批通过 / 驳回 / 撤回都不是"对资源的修改"，
 * 而是"推动一个流程"，用 PUT 改 status 会让审计看不出是谁签的字。
 */
export interface ApprovalRow {
  id: number
  module: string
  action: string
  title: string
  target: string
  params: Record<string, unknown>
  risk: number
  reason: string
  status: number
  status_text: string
  apply_user_id: number
  apply_username: string
  approve_user_id: number
  approve_username: string
  approve_comment: string
  approve_time: string | null
  exec_message: string
  create_time: string
  can_approve: boolean
  can_revoke: boolean
}

export interface ApprovalPage extends PageResult<ApprovalRow> {
  status_map: Record<string, string>
  pending: number
}

export function approvalList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<ApprovalPage>('/approval', params, config)
}

export function approvalRead(id: number) {
  return http.get<ApprovalRow>(`/approval/${id}`)
}

/** 提交申请（终端极高危命令由后端自动提交，这里供其它模块手动发起） */
export function approvalSubmit(data: {
  action: string
  params?: Record<string, unknown>
  target?: string
  reason?: string
}) {
  return http.post<{ id: number }>('/approval', data)
}

export function approvalApprove(data: { id: number; comment?: string }) {
  return http.post<ApprovalRow>('/approval/actions/approve', data)
}

export function approvalReject(data: { id: number; comment: string }) {
  return http.post<null>('/approval/actions/reject', data)
}

export function approvalRevoke(id: number) {
  return http.post<null>('/approval/actions/revoke', { id })
}
