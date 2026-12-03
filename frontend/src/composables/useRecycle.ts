import { getCurrentInstance, inject, provide, ref, type InjectionKey } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { recycleDelete, recycleRestore } from '@/api/recycle'
import { t } from '@/locales'

/** 表格行：回收站只需要它的 id，其余字段不管 */
type RecycleRow = Record<string, any>

/** 当前页面的回收站权限节点（`v-auth` 吃数组，命中任一即可） */
export interface RecycleAuth {
  restore: string[]
  forceDelete: string[]
}

/** 页面没声明时的兜底：空数组 → 相关按钮一律隐藏（后端还会按 type 再校验一次） */
const EMPTY_AUTH: RecycleAuth = { restore: [], forceDelete: [] }

const RECYCLE_AUTH_KEY: InjectionKey<RecycleAuth> = Symbol('recycleAuth')

/**
 * 回收站类型 → 归属菜单 slug。
 *
 * 权限是**按模块**授的：`{归属菜单}:restore` / `{归属菜单}:force_delete`，
 * 也就是「用户管理」下挂一对「恢复/彻底删除回收站数据」，而不是一个跨模块的通用权限。
 *
 * 必须与后端 `RecycleLogic::PERM_MENUS`、插件 `db/recycle.php` 的 `perm` 保持一致
 * （不一致只影响按钮显隐 —— 后端按 `type` 动态校验，不会越权，但会出现
 * 「有权限却看不到按钮」或「点了 403」）。`category` 不在这里：同一张表被字典分类 /
 * 附件分类两个页面共用，由 `useCategoryTree()` 按 module 显式传。
 */
const PERM_MENUS: Record<string, string> = {
  user: 'cccms:user',
  role: 'cccms:role',
  dept: 'cccms:dept',
  post: 'cccms:post',
  dict_type: 'cccms:dict',
  dict_data: 'cccms:dict',
  file: 'cccms:file',
  crontab: 'cccms:crontab',
  data_rule: 'cccms:data_rule',
  menu: 'cccms:menu',
  notice: 'cccms:notice',
}

export interface RecycleOptions {
  /** 切换模式、以及操作完成后重新加载列表 */
  reload: () => void
  /** 当前勾选行的 id（批量操作用）；不传则只支持单行操作 */
  ids?: () => number[]
  /** 清空勾选 */
  clear?: () => void
  /**
   * 归属菜单 slug（默认按 `PERM_MENUS` 推）。
   * 一表多页的类型必须显式传，否则权限会挂到另一个页面去。
   */
  perm?: string
}

/**
 * 模块页的「回收站」开关 + 还原 / 彻底删除。
 *
 * 回收站**既不是独立页面，也不是独立接口**：点一下开关，同一张表改成查已删数据
 * （列表接口带 `trashed=1`），操作列换成「还原 / 彻底删除」，列完全不用动。
 *
 * ⚠️ 必须在 `useTable` **之前**调用：列表闭包在 setup 阶段就会执行一次，
 * 那时 `recycle` 必须已经初始化（否则会撞上 const 的暂时性死区）。
 * `options` 里的回调都是延迟执行的，所以可以安全地引用后面才声明的 `search` / `selection`。
 *
 * 三处用法：
 * ```ts
 * const { recycle, toggle, onRestore, onForceDelete } = useRecycle('user', {
 *   reload: () => search(),
 *   ids: () => selection.value.map((item) => item.id), // 有勾选列才需要
 *   clear: () => { selection.value = [] },
 * })
 * ```
 * 1. 列表 api：`userList({ ...params, trashed: recycle.value ? 1 : 0 })`
 * 2. 表格：`<ArtTable :recycle="recycle" @restore="onRestore" @force-delete="onForceDelete" ...>`
 * 3. 工具栏：`<RecycleToggle :active="recycle" label="用户" @toggle="toggle" />`
 *
 * @param type 后端 RecycleLogic 注册表里的类型（user / role / dict_type …）
 */
export function useRecycle(type: string, options: RecycleOptions) {
  const recycle = ref(false)

  /**
   * 本页的权限节点。往下 provide 给 ArtTable / RecycleToggle / 工具栏 ——
   * 页面自己不用再写一遍 `v-auth`，也不会因为漏改而跟后端校验口径不一致。
   */
  const menu = options.perm ?? PERM_MENUS[type]
  const auth: RecycleAuth = menu ? { restore: [`${menu}:restore`], forceDelete: [`${menu}:force_delete`] } : EMPTY_AUTH
  // 组件外调用（单测）时没有实例，跳过 provide 即可
  if (getCurrentInstance()) {
    provide(RECYCLE_AUTH_KEY, auth)
  }

  /** 目标 id：传了 row 就操作这一行，否则操作当前勾选（批量） */
  function targetIds(row?: RecycleRow): number[] {
    if (!row) {
      return options.ids?.() ?? []
    }
    const id = Number(row.id)
    return Number.isFinite(id) && id > 0 ? [id] : []
  }

  /** 切换数据源：正反两个方向都要重新取数，并清掉上一批勾选 */
  function toggle(): void {
    recycle.value = !recycle.value
    options.clear?.()
    options.reload()
  }

  async function onRestore(row?: RecycleRow): Promise<void> {
    const ids = targetIds(row)
    if (ids.length === 0) {
      return
    }
    try {
      await ElMessageBox.confirm(t('core.table.restoreConfirm', { count: ids.length }), t('core.table.restore'), {
        type: 'warning',
      })
    } catch {
      return
    }
    const res = await recycleRestore({ type, ids })
    ElMessage.success(t('core.table.restoreDone', { count: res?.restored ?? ids.length }))
    options.clear?.()
    options.reload()
  }

  async function onForceDelete(row?: RecycleRow): Promise<void> {
    const ids = targetIds(row)
    if (ids.length === 0) {
      return
    }
    try {
      await ElMessageBox.confirm(
        t('core.table.forceDeleteConfirm', { count: ids.length }),
        t('core.table.forceDelete'),
        { type: 'warning', confirmButtonText: t('core.table.forceDelete') },
      )
    } catch {
      return
    }
    const res = await recycleDelete({ type, ids })
    ElMessage.success(t('core.table.forceDeleteDone', { count: res?.deleted ?? ids.length }))
    options.clear?.()
    options.reload()
  }

  return { recycle, toggle, onRestore, onForceDelete, auth }
}

/**
 * 读取当前页面声明的回收站权限节点（`useRecycle()` 往下 provide）。
 *
 * 组件里直接用它拼 `v-auth`，不要再写死 slug —— 同一对按钮在不同页面归属不同菜单。
 */
export function useRecycleAuth(): RecycleAuth {
  return inject(RECYCLE_AUTH_KEY, EMPTY_AUTH)
}
