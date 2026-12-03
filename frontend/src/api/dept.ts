import { http, type ListRequestConfig } from './request'
import type { MemberUserRow, PageResult } from './types'
import type { BatchResult } from './user'

export interface DeptNode {
  id: number
  name?: string
  leader?: string
  phone?: string
  email?: string
  sort?: number
  status?: number
  parent_id?: number
  children?: DeptNode[]
  [key: string]: unknown
}

/** 部门树；trashed=true 取回收站（平铺已删部门） */
export function deptTree(trashed = false) {
  return http.get<DeptNode[]>('/dept/tree', { trashed: trashed ? 1 : 0 })
}

export function deptSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/dept', data)
}

export function deptUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<null>(`/dept/${id}`, data)
}

export function deptDelete(id: number) {
  return http.del<null>(`/dept/${id}`)
}

// ---- 成员（与角色成员同一套语义：增量增删，不影响用户其它的部门归属） ----

/** 部门成员（分页，`keyword` 搜用户名 / 昵称） */
export function deptUsers(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult<MemberUserRow>>('/dept/users', params, config)
}

/** 候选成员：已排除当前部门下的人；传 `ids` 时按 id 回显（标签用） */
export function deptUserCandidates(params: { id: number; keyword?: string; ids?: number[] }) {
  return http.get<MemberUserRow[]>('/dept/users/candidates', params)
}

/** 加入成员：只增加关联，不影响这些人原有的其它部门 */
export function deptUsersAdd(data: { id: number; ids: number[] }) {
  return http.post<BatchResult>('/dept/actions/add-users', data)
}

/** 移出成员：只删除部门关联，用户本身不动 */
export function deptUsersRemove(data: { id: number; ids: number[] }) {
  return http.post<BatchResult>('/dept/actions/remove-users', data)
}
