export interface PageResult<T = Record<string, unknown>> {
  total: number
  list: T[]
}

/**
 * 角色 / 部门成员行。
 *
 * 成员接口只下发安全字段（不含密码、登录 IP 这类审计列），前端也不该假设还有别的。
 */
export interface MemberUserRow {
  id: number
  username: string
  nickname: string
  avatar?: string
  status: number
  create_time?: string
}

export interface MenuNode {
  id: number
  parent_id: number
  type: number
  title: string
  path: string
  component: string
  icon: string
  sort: number
  node: string
  status: number
  /** 高危节点的一句话说明（后端 PermissionHint 下发；普通节点没有该键） */
  hint?: string
  /**
   * 该节点由 `db/menu.php` 声明（后端菜单管理树下发）。
   *
   * true 时父级 / 路由 / 组件不允许在界面上改：改了下一次同步仍会被覆盖，
   * 只允许微调标题 / 图标 / 排序 / 状态。
   */
  declared?: boolean
  children?: MenuNode[]
}
