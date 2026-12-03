import { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

/*
 * 字典模块：REST 语义（规则见 server/README.md 的「接口约定」）。
 *
 *   字典类型  集合 `/dict`           GET 列表 / POST 新建
 *             条目 `/dict/{id}`      PUT 更新 / DELETE 删除
 *             动作 `/dict/actions/{verb}`  批量启停、批量删除
 *   字典数据  `/dict/data`（子资源，同上）
 *
 * 函数名保持 `dictXxx` 不变：页面只关心"做什么"，不关心"打到哪个 method"。
 */

export function dictTypeList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult>('/dict', params, config)
}

export function dictTypeSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/dict', data)
}

export function dictTypeUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<null>(`/dict/${id}`, data)
}

export function dictTypeDelete(id: number) {
  return http.del<null>(`/dict/${id}`)
}

export interface DictDataRow {
  id: number
  type_id: number
  label: string
  value: string
  sort: number
  status: number
  remark?: string
  [key: string]: unknown
}

/** 字典数据；trashed=true 取回收站（只看该类型下已删的数据） */
export function dictDataList(typeId: number, trashed = false) {
  return http.get<DictDataRow[]>('/dict/data', {
    type_id: typeId,
    trashed: trashed ? 1 : 0,
  })
}

export function dictDataSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/dict/data', data)
}

export function dictDataUpdate(data: Record<string, unknown>) {
  const id = Number(data.id ?? 0)
  return http.put<null>(`/dict/data/${id}`, data)
}

export function dictDataDelete(id: number) {
  return http.del<null>(`/dict/data/${id}`)
}

/** 批量操作结果：不可见 / 已删除的 id 会被跳过并回传 */
export interface DictBatchResult {
  affected: number
  skipped: number[]
}

export function dictTypeBatchStatus(ids: number[], status: number) {
  return http.post<DictBatchResult>('/dict/actions/batch-status', { ids, status })
}

export function dictTypeBatchDelete(ids: number[]) {
  return http.post<DictBatchResult>('/dict/actions/batch-delete', { ids })
}

export function dictDataBatchStatus(ids: number[], status: number) {
  return http.post<DictBatchResult>('/dict/data/actions/batch-status', { ids, status })
}

export function dictDataBatchDelete(ids: number[]) {
  return http.post<DictBatchResult>('/dict/data/actions/batch-delete', { ids })
}
