import { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

export function postList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult>('/post', params, config)
}

export function postSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/post', data)
}

export function postUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<null>(`/post/${id}`, data)
}

export function postDelete(id: number) {
  return http.del<null>(`/post/${id}`)
}

/** 批量操作结果：越权 / 下挂用户的岗位会被跳过并回传 */
export interface PostBatchResult {
  affected: number
  skipped: number[]
}

export function postBatchStatus(ids: number[], status: number) {
  return http.post<PostBatchResult>('/post/actions/batch-status', { ids, status })
}

export function postBatchDelete(ids: number[]) {
  return http.post<PostBatchResult>('/post/actions/batch-delete', { ids })
}
