import { http } from './request'
import type { MenuNode } from './types'

/** 菜单树；trashed=true 取回收站（平铺已删节点） */
export function menuTree(trashed = false) {
  return http.get<MenuNode[]>('/menu/tree', { trashed: trashed ? 1 : 0 })
}

export function userTree() {
  return http.get<MenuNode[]>('/menu/user-tree')
}

export function menuSave(data: Record<string, unknown>) {
  return http.post<{ id: number }>('/menu', data)
}

export function menuUpdate(data: Record<string, unknown>) {
  // id 从请求体挪到路径：调用方仍按原样传整个表单，这里只做拆分
  const id = Number(data.id ?? 0)
  return http.put<null>(`/menu/${id}`, data)
}

export function menuDelete(id: number) {
  return http.del<null>(`/menu/${id}`)
}

/**
 * 声明漂移（db/menu.php 与库、#[Permission] 注解与按钮节点是否一致）。
 *
 * `buttons_missing` 非空说明「注解改了但没跑同步」：按钮在授权树里勾不到，
 * 接口却已经开始校验 —— 典型表现是「按钮不显示 + 403」。
 */
export interface MenuDrift {
  /** 声明了但库里没有（或躺在回收站） */
  missing: string[]
  /** 库里有但声明里没有（界面自建的菜单，需补进声明文件） */
  extra: string[]
  /** 结构字段被界面改过，下次同步会被覆盖 */
  mismatch: Record<string, string[]>
  /** 注解 / 内置按钮里有、库里没有（需要跑 perm 同步） */
  buttons_missing: string[]
  /** 库里有、代码里已没有的按钮节点（僵尸节点） */
  buttons_extra: string[]
}

export function menuDrift() {
  return http.get<MenuDrift>('/menu/drift')
}
