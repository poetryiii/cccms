import { http, type ListRequestConfig } from './request'
import type { MemberUserRow, PageResult } from './types'
import type { BatchResult } from './user'

export function roleList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult>('/role', params, config)
}

export interface RoleTreeNode {
  id: number
  name: string
  code: string
  parent_id: number
  data_scope: number
  sort: number
  status: number
  children?: RoleTreeNode[]
  [key: string]: unknown
}

export function roleTree() {
  return http.get<RoleTreeNode[]>('/role/tree')
}

export function roleRead(id: number) {
  return http.get<Record<string, unknown>>(`/role/${id}`)
}

/**
 * 保存角色后的授权体检结果。
 *
 * `warnings` 是「保存成功、但值得再看一眼」的人话提示（如「有按钮没菜单」），
 * 空数组表示没发现问题 —— 它是**提示**，不是错误，保存一定已经生效。
 */
export interface RoleSaveResult {
  id: number
  warnings: string[]
}

export function roleSave(data: Record<string, unknown>) {
  return http.post<RoleSaveResult>('/role', data)
}

export function roleUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<Pick<RoleSaveResult, 'warnings'>>(`/role/${id}`, data)
}

export function roleDelete(id: number) {
  return http.del<null>(`/role/${id}`)
}

/** 复制角色：档位与**自身**节点授权一并复制（status=0 即「另存为模板」） */
export function roleCopy(data: { id: number; name?: string; code?: string; parent_id?: number; status?: number }) {
  return http.post<{ id: number }>('/role/actions/copy', data)
}

// ---- 成员（增量增删，与用户页的「批量分配」整体替换语义区分开） ----

/** 角色成员（分页，`keyword` 搜用户名 / 昵称） */
export function roleUsers(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult<MemberUserRow>>('/role/users', params, config)
}

/** 候选成员：已排除当前角色下的人；传 `ids` 时按 id 回显（标签用） */
export function roleUserCandidates(params: { id: number; keyword?: string; ids?: number[] }) {
  return http.get<MemberUserRow[]>('/role/users/candidates', params)
}

/** 加入成员：只增加关联，不影响这些人原有的其它角色 */
export function roleUsersAdd(data: { id: number; ids: number[] }) {
  return http.post<BatchResult>('/role/actions/add-users', data)
}

/** 移出成员：只删除角色关联，用户本身不动 */
export function roleUsersRemove(data: { id: number; ids: number[] }) {
  return http.post<BatchResult>('/role/actions/remove-users', data)
}

// ---- 业务资源授权（角色 → 具体账户 / 链接 / 企业） ----

export interface ResourceType {
  value: string
  label: string
  /** 该类型是否由插件提供了候选列表（true = 远程多选，false = 只能手输 ID） */
  remote?: boolean
}

export interface ResourceOption {
  value: string
  label: string
}

/**
 * 某角色在指定类型下的授权清单 + 该类型的候选资源（同时下发类型字典）。
 *
 * `resource_type` 传空串 = 只取类型字典（类型来自各插件登记，前端不硬编码）；
 * `keyword` 只影响候选 `options`，不影响已保存的 `ids`；
 * `remote=false` 表示该类型没登记 provider，前端退回手输 ID。
 */
export function roleResourceIndex(params: { id: number; resource_type: string; keyword?: string }) {
  return http.get<{ types: ResourceType[]; ids: string[]; options: ResourceOption[]; remote: boolean }>(
    '/role/resources',
    params,
  )
}

/**
 * 整体替换授权（空 ids = 清空 = 恢复「不收窄」）。
 *
 * 打到**集合本身**而不是 `/resources/save`：后端只有 `POST /role/resources`
 * （与 `GET /role/resources` 配对，路径里不带动词），旧的 `/resources/save` 会 404。
 */
export function roleResourceSave(data: { id: number; resource_type: string; ids: string[] }) {
  return http.post<null>('/role/resources', data)
}

// ---- 角色权限对比（只读） ----

export interface RoleCompareRole {
  id: number
  name: string
  code: string
  data_scope: number
}

export interface RoleCompareNode {
  node: string
  title: string
}

export interface RoleCompareResult {
  left: RoleCompareRole
  right: RoleCompareRole
  nodes: {
    /** 只有基准角色有（有效权限，含继承） */
    only_left: RoleCompareNode[]
    /** 只有对照角色有 */
    only_right: RoleCompareNode[]
    /** 两边都有，不算差异，只给一个数量 */
    common: number
  }
  scope: {
    left: number
    right: number
    /** 按模块档位里取值不同的键 */
    map: { key: string; left: number | null; right: number | null }[]
  }
}

/** 两个角色的权限差异（比的是有效权限：自身 + 继承） */
export function roleCompare(params: { left: number; right: number }) {
  return http.get<RoleCompareResult>('/role/compare', params)
}

// ---- 授权变更流水（只追加；后端 RoleGrantRecorder 写入） ----

/** 动作：与后端 `RoleGrantRecorder` 的常量一一对应 */
export type RoleGrantAction = 'create' | 'delete' | 'grant' | 'revoke' | 'change'

export interface RoleGrantLogRow {
  id: number
  role_id: number
  role_name: string
  action: RoleGrantAction | string
  /**
   * 变更对象：
   *   · 节点 slug（授予 / 收回）
   *   · `data_scope` / `scope:<表名>`（档位）
   *   · `resource:<类型>:<id>`（业务资源白名单）
   *   · `copy_from`（复制来源）
   *   · 空串 = 角色级事件（新建 / 删除）
   */
  target: string
  /** 对象标题快照：节点标题、资源类型名、来源角色名 */
  target_title: string
  before_value: string
  after_value: string
  operator_id: number
  operator_name: string
  /** 与 sys_log 同源，可在两处互查同一次操作 */
  trace_id: string
  create_time: string
}

/**
 * 某角色的授权变更流水（新的在前）。
 *
 * `action` 是逗号分隔的多选值（与列表页其它筛选同一套写法）。
 */
export function roleGrantLogs(params: { id: number; action?: string; page?: number; limit?: number }) {
  const { id, ...query } = params
  return http.get<PageResult<RoleGrantLogRow>>(`/role/${id}/logs`, query)
}

// ---- 作用域授权（用户 × 角色 × 部门，可带有效期） ----

/**
 * 一条作用域授权。
 *
 * 与「用户分配角色」的分工：那边决定**拥有哪些角色**（人事归属），
 * 这边决定**这些角色在哪些部门生效**（授权事实，可带期限）。
 */
export interface RoleScopeRow {
  id: number
  user_id: number
  role_id: number
  dept_id: number
  /** 空 = 立即生效 */
  valid_from: string | null
  /** 空 = 长期有效 */
  valid_to: string | null
  /** 空 = 未收回；到期任务回收后也写这里，与手动收回同一口径 */
  revoked_at: string | null
  reason: string
  revoke_reason: string
  granted_by: number
  granted_by_name: string
  create_time: string
  update_time: string
  /** 后端算好的「生效中」：未收回 + 已到开始时间 + 未过截止时间 */
  active: boolean
  /** `valid_to` 已过（不等于已收回：还没被任务扫到的那一小段时间） */
  expired: boolean
}

/** 某人的作用域授权；`include_inactive=1` 连已收回 / 已到期的一起返回 */
export function roleScopes(params: { user_id: number; include_inactive?: number }) {
  return http.get<RoleScopeRow[]>('/role/scopes', params)
}

/**
 * 授予 / 改期。
 *
 * 同一 (用户, 角色, 部门) 只有一行，重复授予等于把期限改掉并重新生效；
 * 用户没有该角色时后端会拒绝（作用域授权只在持有角色的前提下生效）。
 */
export function roleScopeGrant(data: {
  user_id: number
  role_id: number
  dept_id: number
  /** `Y-m-d` 或 `Y-m-d H:i:s`；空串 = 立即 */
  valid_from?: string
  /** 空串 = 长期；已过去的截止时间会被拒绝 */
  valid_to?: string
  reason?: string
}) {
  return http.post<RoleScopeRow>('/role/scopes', data)
}

/** 收回（幂等：已收回的重复调用不报错）；到期回收由后端定时任务负责 */
export function roleScopeRevoke(data: { id: number; reason?: string }) {
  return http.post<null>('/role/scopes/actions/revoke', data)
}
