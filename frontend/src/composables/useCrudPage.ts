import { computed, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { confirmDanger } from '@/utils/confirm'
import { useUserStore } from '@/stores/user'
import { useFormDialog, type UseFormDialogOptions } from './useFormDialog'
import { useTable, type UseTableOptions } from './useTable'

/**
 * 页面级 CRUD 组合（序号 57）：把「取数 + 分页 + 弹窗 + 删除 + 权限按钮」收成一处。
 *
 * ## 为什么是「组合」而不是「通用页面组件」
 *
 * 配置化列表（`ArtTable` + `useTable`）已经解决了列 / 搜索 / 列设置 / 右键菜单；
 * 真正逐页重复的是**页面脚本**：同样的 `useTable` 接线、同样的删除确认、
 * 同样的「弹窗成功后刷新」。这些是纯组合逻辑，抽成 composable 不会有模板层的兼容问题。
 *
 * 而模板层刻意**不做**统一封装：树表、主子表、看板式页面的布局差异极大，
 * 硬套一个 `<CrudPage>` 必然要开一堆 slot 才能用，最后比手写还长。
 *
 * ## 「整页手写覆盖」的口子
 *
 * - 只取列表：`const { table } = useCrudPage({ table: {...} })`，弹窗 / 删除一概不传；
 * - 只取弹窗：`options.form` 不传时 `dialog` 为 `null`，页面自己用 `useFormDialog`；
 * - 全手写：本 composable 不做任何全局副作用（不注册路由、不改 store），
 *   页面直接 `useTable` + `useFormDialog` 即可，与本函数并存不冲突。
 *
 * 因此「遇到树表 / 主子表一定破」这条风险被绕开了：破的是抽象，不是页面。
 */

export interface UseCrudPageOptions<T extends object, Q extends object> {
  /** 列表配置（直接透传给 `useTable`） */
  table: UseTableOptions<T, Q>

  /**
   * 表单弹窗配置（直接透传给 `useFormDialog`）。
   *
   * 不传 = 该页面没有新增 / 编辑弹窗（纯列表、审批流、详情页）。
   * `onSuccess` 会在页面自己的回调之后自动追加一次列表刷新。
   */
  form?: Omit<UseFormDialogOptions<T>, 'onSuccess'> & {
    onSuccess?: () => void | Promise<void>
  }

  /** 单条删除接口（`id` 由 `idOf` 取，默认 `row.id`） */
  remove?: (id: number) => Promise<unknown>

  /** 批量删除接口（不传则没有 `removeSelected`） */
  batchRemove?: (ids: number[]) => Promise<unknown>

  /** 行 → 主键；默认 `row.id` */
  idOf?: (row: T) => number

  /** 删除确认文案（单条 / 批量分别给，走 i18n） */
  removeConfirm?: (rows: T[]) => string
  /** 删除确认标题 */
  removeTitle?: string
  /** 删除成功提示（默认「删除成功」） */
  removeSuccess?: (count: number) => string
}

/**
 * @example
 * ```ts
 * const { list, loading, total, page, limit, query, load, onPageChange, onLimitChange,
 *         selection, onSelectionChange, dialog, openCreate, openEdit, submitForm,
 *         removeOne, removeSelected, can } = useCrudPage<PostRow, PostQuery>({
 *   table: { api: postList, initialQuery: { name: '' } },
 *   form: { empty: () => ({ id: 0, name: '' }), submit: (d) => (d.id ? postUpdate(d) : postSave(d)) },
 *   remove: postDelete,
 *   batchRemove: postBatchDelete,
 * })
 * ```
 */
export function useCrudPage<T extends object, Q extends object>(options: UseCrudPageOptions<T, Q>) {
  const user = useUserStore()

  // 列表页的通用语义：写操作后由页面 `markStale`，切回标签页时才刷新一次。
  // 「每次切回都刷新」会让 300ms 的 loading 反复闪，而多数时候数据没变。
  const table = useTable<T, Q>({
    refreshOnActivated: 'stale',
    ...options.table,
  })

  const idOf = options.idOf ?? ((row: T): number => Number((row as Record<string, unknown>).id ?? 0))

  // 弹窗成功后自动刷新列表：这一步几乎每个页面都要写，且在「先提示后刷新」的顺序上常写错
  const dialog = options.form
    ? useFormDialog<T>({
        ...options.form,
        onSuccess: async () => {
          await options.form?.onSuccess?.()
          await table.load()
        },
      })
    : null

  /** 按钮权限（脚本里用；模板里用 `v-auth` 指令，二者同一份口径） */
  function can(node: string | string[]): boolean {
    return user.hasAuth(node)
  }

  /** 删除确认：默认文案是「确定删除选中的数据？」，页面可按模块覆盖 */
  async function confirmRemove(rows: T[]): Promise<boolean> {
    const message = options.removeConfirm?.(rows)
      ?? (rows.length > 1 ? `确定删除 ${rows.length} 条？` : '确定删除这条数据？')

    // 标题默认值只做兜底：需要走 i18n 的页面传 `removeTitle: t('...')`
    return confirmDanger(message, options.removeTitle ?? '请确认')
  }

  function reportRemoved(count: number): void {
    ElMessage.success(options.removeSuccess?.(count) ?? '删除成功')
  }

  /** 单条删除（确认 → 调接口 → 提示 → 刷新） */
  async function removeOne(row: T): Promise<boolean> {
    if (!options.remove) {
      return false
    }
    if (!(await confirmRemove([row]))) {
      return false
    }

    try {
      await options.remove(idOf(row))
      reportRemoved(1)
      await table.load()
      return true
    } catch {
      // 失败提示由请求拦截器统一处理；这里只保证「不刷新、不提示成功」
      return false
    }
  }

  /** 批量删除（取当前选中行；未选 / 未配置 batchRemove 时返回 false） */
  async function removeSelected(): Promise<boolean> {
    const rows = table.selection.value as T[]
    if (!options.batchRemove || rows.length === 0) {
      return false
    }
    if (!(await confirmRemove(rows))) {
      return false
    }

    try {
      await options.batchRemove(rows.map(idOf))
      reportRemoved(rows.length)
      await table.load()
      return true
    } catch {
      return false
    }
  }

  // 弹窗状态逐个透出而不是把 `dialog` 展开：展开 null 分支会让返回类型变成联合类型，
  // 页面里 `openCreate()` 直接报「可能为 undefined」。这里给稳定类型 + 空实现兜底。
  const formVisible = dialog?.visible ?? ref(false)
  const saving = dialog?.saving ?? ref(false)
  const form = (dialog?.form ?? reactive({})) as T
  const isEdit = dialog?.isEdit ?? computed(() => false)

  function openCreate(preset?: Partial<T>): void {
    dialog?.openCreate(preset)
  }

  async function openEdit(record: Partial<T> | string | number): Promise<void> {
    await dialog?.openEdit(record)
  }

  function resetForm(): void {
    dialog?.reset()
  }

  async function submitForm(): Promise<boolean> {
    return dialog ? dialog.submitForm() : false
  }

  return {
    // 列表：全量透出，页面按需使用（不透出就无法「只做筛选不做弹窗」）
    table,
    list: table.list,
    loading: table.loading,
    loadFailed: table.loadFailed,
    total: table.total,
    page: table.page,
    limit: table.limit,
    query: table.query,
    sort: table.sort,
    selection: table.selection,
    load: table.load,
    search: table.search,
    reset: table.reset,
    onPageChange: table.onPageChange,
    onLimitChange: table.onLimitChange,
    onSelectionChange: table.onSelectionChange,

    // 弹窗（无表单页面时是空实现，模板照常渲染也不会报错）
    formVisible,
    saving,
    form,
    isEdit,
    openCreate,
    openEdit,
    resetForm,
    submitForm,

    // 权限按钮 + 删除
    can,
    removeOne,
    removeSelected,
  }
}
