import { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

/*
 * 用户模块：REST 语义的样板（规则见 docs/接口规范.md）。
 *
 *   集合 `/user`        GET 列表 / POST 新建
 *   条目 `/user/{id}`   GET 详情 / PUT 更新 / DELETE 删除
 *   动作 `/user/actions/{verb}`  批量、重置密码
 *
 * 函数名保持 `userXxx` 不变：页面只关心"做什么"，不关心"打到哪个 method"。
 */

export function userList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult>('/user', params, config)
}

export function userRead(id: number) {
  return http.get<Record<string, unknown>>(`/user/${id}`)
}

/** 权限来源：每条权限是哪个角色给的（直接 / 继承） */
export interface UserPermissionProvider {
  role_id: number
  role_name: string
  /** direct = 直接授给此人；inherited = 沿父角色继承而来 */
  source: 'direct' | 'inherited'
  /** 继承时，是从哪个直接角色一路继承上来的（空串表示直接） */
  via: string
}

export interface UserPermissionNode {
  node: string
  title: string
  /** 归属菜单的 slug（节点本身就是菜单时为空串） */
  menu: string
  /** 归属菜单的本地化标题；无父级时为空串 */
  menu_title: string
  /** 高危节点的一句话说明（无登记为空串） */
  hint: string
  providers: UserPermissionProvider[]
}

export interface UserPermissionRole {
  id: number
  name: string
  code: string
  source: 'direct' | 'inherited'
  depth: number
  via: string
  is_readonly: number
  data_scope: number
  node_count: number
}

export interface UserPermissionProfile {
  user: { id: number; username: string; nickname: string }
  roles: UserPermissionRole[]
  total: number
  nodes: UserPermissionNode[]
}

export function userPermissions(id: number) {
  return http.get<UserPermissionProfile>(`/user/${id}/permissions`)
}

export function userSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/user', data)
}

export function userUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<null>(`/user/${id}`, data)
}

export function userDelete(id: number) {
  return http.del<null>(`/user/${id}`)
}

export function userResetPassword(data: { id: number; password: string }) {
  return http.post<null>('/user/actions/reset-password', data)
}

/** 一键回收结果：被清掉的直接角色数量与名字（部门 / 岗位不受影响） */
export interface RevokeRolesResult {
  revoked: number
  roles: string[]
}

/**
 * 一键回收：清空某人的全部直接角色（离职 / 调岗）。
 *
 * 每个被收回的角色都会写进授权变更流水，接口调用另有操作日志。
 */
export function userRevokeRoles(id: number) {
  return http.post<RevokeRolesResult>('/user/actions/revoke-roles', { id })
}

/** 批量操作结果：越权 / 受保护的 id 会被跳过并回传 */
export interface BatchResult {
  affected: number
  skipped: number[]
}

/** 批量启用 / 禁用（禁用后对方下一次请求即 401） */
export function userBatchStatus(ids: number[], status: number) {
  return http.post<BatchResult>('/user/actions/batch-status', { ids, status })
}

export function userBatchDelete(ids: number[]) {
  return http.post<BatchResult>('/user/actions/batch-delete', { ids })
}

/** 批量分配角色 / 部门 / 岗位：传了哪个键就整体替换哪个关联，未传的保持原样 */
export function userBatchAssign(data: {
  ids: number[]
  role_ids?: number[]
  dept_ids?: number[]
  post_ids?: number[]
}) {
  return http.post<BatchResult>('/user/actions/batch-assign', data)
}
