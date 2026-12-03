/**
 * `ArtTable` 的全部状态与逻辑。
 *
 * 拆分动机：`ArtTable.vue` 原本约 2700 行（模板 + 逻辑 + 样式），是全站复用面最广、
 * 却最难被单人完整读一遍的文件。模板已经按「搜索区 / 工具栏 / 列头筛选 / 单元格 / 列设置」
 * 拆成子组件后，剩下的这堆响应式状态若继续留在组件里，外壳仍然轻不下来 ——
 * 于是统一搬到这里，组件只做「取值 → 绑定」。
 *
 * 约定：
 *  - **不改行为**。所有逻辑逐段从原组件迁出，注释一并保留（它们解释了为什么这么写）；
 *  - 只接收 `props / emit / page / limit` 四样东西，页面无需感知本 composable 存在；
 *  - 返回值按「模板要用的名字」平铺，另外给子组件准备了几个稳定的分组对象
 *    （`searchDrafts` / `filterDrafts` / `columnSettings`），避免每次渲染新建对象导致子组件空跑。
 */
import { computed, inject, nextTick, onBeforeUnmount, onMounted, reactive, ref, useSlots, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import { useEventListener, useResizeObserver } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { useBreakpoint } from '@/composables/useBreakpoint'
import { useColumnSettings } from '@/composables/useColumnSettings'
import { useColumnWidths } from '@/composables/useColumnWidths'
import { useDateShortcuts } from '@/composables/useDateShortcuts'
import { useRecycleAuth } from '@/composables/useRecycle'
import { loadDictOptions } from '@/composables/useDict'
import { TABLE_FILTER_KEY, TABLE_SORT_KEY } from '@/composables/useTable'
import { densityPreference, setDensityPreference, type TableSize } from '@/composables/useTableSize'
import { clampToViewport } from '@/utils/placement'
import { MAX_PAGE_SIZE } from '@/utils/pagination'
import { isEditChanged, normalizeEditValue } from '@/utils/edit'
import { treeExpandPlan } from '@/utils/tree'
import {
  FIT_GUTTER,
  FIT_MIN_WIDTH,
  MAX_MEASURE_CELLS,
  RECYCLE_FIT_KEY,
  cellTextOf,
  declaredMinWidthOf,
  endKeyOf,
  filterKeyOf,
  fitClassOf,
  isFitWidth,
  isMultiFilter,
  optionsOf,
  startKeyOf,
  type FilterDrafts,
} from '@/utils/artTable'
import type { ArtTableColumn, ArtTableFilterOption } from '@/types/table'
import type { ArtTableEmitFn, ArtTableInstance, ArtTableProps } from '@/components/core/art-table/types'

export interface UseArtTableOptions {
  /** 组件的 props（已套用默认值） */
  props: ArtTableProps
  /** 组件的 emit */
  emit: ArtTableEmitFn
  /** 分页页码（页面 `v-model:page`） */
  page: Ref<number>
  /** 每页条数（页面 `v-model:limit`） */
  limit: Ref<number>
  /**
   * el-table 实例。**必须由 SFC 声明后传进来**：模板里要写 `ref="tableRef"`，
   * 而由本函数创建再解构出去的 ref 在编译器看来只是「也许是 ref」的绑定，
   * 模板 ref 的回填不保证落到 `.value` 上（量宽 / 排序同步 / doLayout 全靠它）。
   */
  tableRef: Ref<ArtTableInstance | undefined>
  /** 右键菜单容器（同样是模板 ref，理由同上） */
  ctxMenuRef: Ref<HTMLElement | null>
}

export function useArtTable(options: UseArtTableOptions) {
  const { props, emit, page, limit, tableRef, ctxMenuRef } = options

  // `locale` 用来在切语言后重算自适应列宽（表头 / 按钮文案变长时列宽要跟着变）
  const { t, locale } = useI18n({ useScope: 'global' })

  /**
   * 断点：
   *  - `isMobile`（≤768）—— 手机竖屏：搜索区单列、工具栏收敛、隐私列点击展开；
   *  - `isTablet`（≤900）—— 布局整体降级：此时内容区已改为「整页滚动」（见 LayoutContent.vue），
   *    表格不能再按 `height="100%"` 撑满容器，否则高度链断掉、表格会塌成一条。
   *  - `isTouch` —— 主指针无 hover，用来把「只有 hover 才出现」的交互补成点击。
   */
  const { isMobile, isTablet, isTouch } = useBreakpoint()

  const route = useRoute()
  const slots = useSlots()

  /**
   * 实际生效的密度档位（表格本体）。
   *
   * 优先级：**用户偏好 > 页面的 size prop > 'default'**。
   * 偏好排在 prop 之前是有意的 —— 它是用户主动选的，
   * 若让页面的默认值盖过它，就会出现「我明明设了紧凑，一进某个页面又变回去」。
   * 末位的 'default' 等价于 Element Plus 的全局尺寸配置。
   */
  const effectiveSize = computed<TableSize>(() => densityPreference.value || props.size || 'default')

  /**
   * 传给 `el-table` 的 height：`'auto'` 时传 undefined（不设固定高度，表格按内容自然铺开）。
   *
   * 【为什么必须有这个分支】`'100%'` 只在**父容器高度确定**时成立（`.art-fill` 的 flex 链：
   * `.layout-content-inner` → `.art-fill` → `.art-table` 一路都是确定高度）。
   * 一旦父容器的高度是由内容撑开的 —— 典型是「`.art-scroll` 页面里把表格放进
   * `el-row > el-col > el-card`」—— el-table 会陷入反馈循环：
   * 量到内容高度 `offsetHeight` → 触发 `doLayout()` 并回灌 `bodyScrollHeight` → 表格更高 → 再量…
   * 表现就是**页面竖向滚动条持续增长（高度无限膨胀）**，`/demo/material` 就踩过这个坑，
   * 同时控制台反复刷 `ResizeObserver loop completed with undelivered notifications`。
   *
   * 判定规则很简单：**表格要在容器内部滚动（撑满一屏）→ 用 `.art-fill` + 默认 `'100%'`；
   * 表格让页面整体滚动 → 传 `'auto'`**。两者混用就会出现上面那个循环。
   */
  const tableHeight = computed(() => {
    if (props.height === 'auto') {
      return undefined
    }
    /*
     * 窄屏（≤900px）：内容区已改成「整页滚动」（见 LayoutContent.vue），
     * 父容器高度由内容撑开，此时再传 `'100%'` 会让 el-table 量到一个没有确定值的父高度 ——
     * 表现是表格塌成一条（量到 0）或反复量到新高度。统一按 `'auto'` 处理，
     * 让表格按内容铺开、由页面滚动，这正是手机端想要的形态。
     *
     * 页面显式传的数字高度（px）不动：那是页面明确要一个固定视窗的场景。
     */
    if (isTablet.value && props.height === '100%') {
      return undefined
    }

    return props.height
  })

  /**
   * 实际生效的控件尺寸（工具栏 / 搜索区，含页面插槽传进来的按钮）。
   *
   * 与 `effectiveSize` **共用同一份密度偏好** —— 用户要的是「这一屏挤不挤」，
   * 而不是分别调表格和按钮。各自的 prop 仍作为回退，方便页面声明自己的默认档位。
   */
  const effectiveButtonSize = computed<TableSize>(() => densityPreference.value || props.buttonSize || 'default')

  /** 密度下拉的选择：三个档位直接落库 */
  function onDensityChange(command: string | number | object): void {
    setDensityPreference(String(command) as TableSize)
  }

  /** 当前勾选行（仅用于回收站模式的批量按钮） */
  const selected = ref<any[]>([])

  /* ---- 筛选方案 / 排序（控制器由页面 useTable provide，页面零配置） ---- */
  const tableFilter = inject(TABLE_FILTER_KEY, null)
  const tableSort = inject(TABLE_SORT_KEY, null)

  /**
   * 回收站「还原 / 彻底删除」的权限节点：由页面 `useRecycle()` provide。
   *
   * 权限是**按模块**授的（`cccms:user:restore` 之类），写死在组件里就会变成
   * 「所有页面的按钮都看同一个权限」。页面没 provide 时是空数组 → 按钮不渲染
   * （后端仍会按 `type` 再校验一次，不会越权）。
   */
  const recycleAuth = useRecycleAuth()

  /**
   * 表格「浏览器内全屏」。
   *
   * 给**整张卡片**（`.art-table-main`，含工具栏）加 `.is-fullscreen`（`position: fixed; inset: 0`），
   * 铺满浏览器可视区；不动布局、不进系统级全屏。工具栏保留在顶部，所以「退出全屏」按钮始终可点。
   * 三个配套动作：
   *  1. 锁 body 纵向滚动（否则背后页面还能滚，看起来像两页叠在一起）；
   *  2. 进/出都 `doLayout()`，让 el-table 按新宽度重排列宽；
   *  3. Esc 退出 + 路由切换自动退出（避免离开页面后 body 还锁着滚动）。
   */
  const isFullscreen = ref(false)

  function toggleFullscreen(): void {
    isFullscreen.value = !isFullscreen.value
  }

  function onFullscreenKeydown(event: KeyboardEvent): void {
    if (isFullscreen.value && event.key === 'Escape') {
      isFullscreen.value = false
    }
  }

  useEventListener(document, 'keydown', onFullscreenKeydown)

  watch(isFullscreen, async (on) => {
    document.body.style.overflow = on ? 'hidden' : ''
    await nextTick()
    tableRef.value?.doLayout()
  })

  // 切到别的页面 / 关闭当前页签时恢复，否则 body 会一直不能滚动
  watch(
    () => route.fullPath,
    () => {
      isFullscreen.value = false
    },
  )

  onBeforeUnmount(() => {
    document.body.style.overflow = ''
  })

  function clearSelection(): void {
    tableRef.value?.clearSelection()
  }

  /* ---- 行内编辑（列的 editable 声明） ---- */
  /**
   * 编辑态归属**单元格**而不是整行：表格里一次只改一个格子，行级编辑态会让
   * 「点第二列时第一列还没提交」这类时序问题变成常态。
   */
  const editingCell = ref<{ key: unknown; prop: string } | null>(null)
  const editingValue = ref<unknown>(null)
  /**
   * 改过的单元格：`rowKey → 改过的字段集合`。
   *
   * 记到字段级而不是行级，才能在「页面拒绝了某一个格子」时只回滚那一格
   * （行级记录一旦删掉，同一行其它有效的改动也一起不算了）。
   */
  const changedCells = ref<Map<unknown, Set<string>>>(new Map())

  function rowKeyOf(row: Record<string, any>): unknown {
    return props.rowKey ? row[props.rowKey] : row
  }

  function isEditingCell(row: Record<string, any>, prop: string): boolean {
    return editingCell.value?.key === rowKeyOf(row) && editingCell.value?.prop === prop
  }

  /** 全局锁定（`editDisabled`）优先于列上声明的行级只读判断 */
  function isEditReadonly(col: ArtTableColumn, row: Record<string, any>): boolean {
    return Boolean(props.editDisabled) || Boolean(col.editable?.readonly?.(row))
  }

  /** 单元格展示文本（列上有 formatter 时走 formatter） */
  function cellText(col: ArtTableColumn, row: Record<string, any>, index: number): string {
    return cellTextOf(col, row, index)
  }

  function startEdit(row: Record<string, any>, col: ArtTableColumn): void {
    if (!col.editable || isEditReadonly(col, row)) {
      return
    }
    editingCell.value = { key: rowKeyOf(row), prop: col.prop }
    editingValue.value = row[col.prop] ?? (col.editable.type === 'number' ? undefined : '')
  }

  /**
   * 提交当前单元格。
   *
   * 先清编辑态再比较：`el-input` 的 `blur` 与 `change` 可能连着触发两次，
   * 不清状态的话第二次会拿 `editingValue` 再提交一遍（值没变时靠 `isEditChanged` 也挡不住「先改后改回」的压力）。
   */
  function commitEdit(): void {
    const cell = editingCell.value
    if (!cell) {
      return
    }
    editingCell.value = null

    const row = props.data.find((item) => rowKeyOf(item) === cell.key)
    const col = props.columns.find((item) => item.prop === cell.prop)
    if (!row || !col) {
      return
    }

    const value = normalizeEditValue(col.editable?.type, editingValue.value)
    const oldValue = row[cell.prop]
    if (!isEditChanged(oldValue, value)) {
      return
    }

    // 就地改行数据（页面拿到的 data 是同一份引用），再通知页面去持久化
    row[cell.prop] = value
    const next = new Map(changedCells.value)
    const fields = new Set(next.get(cell.key) ?? [])
    fields.add(cell.prop)
    next.set(cell.key, fields)
    changedCells.value = next
    emit('cell-change', { row, prop: cell.prop, value, oldValue })
  }

  function cancelEdit(): void {
    editingCell.value = null
  }

  /**
   * 编辑草稿的写入入口。
   *
   * 模板里**不能**直接写 `editingValue = $event`：它是从 composable 解构出来的 ref，
   * 编译器无法判定它是 ref，赋值只会替换绑定而不会触发更新。统一走这个函数。
   */
  function setEditingValue(value: unknown): void {
    editingValue.value = value
  }

  /** 有改动的行（按 rowKey 去重，返回的是 `data` 里的同一份对象） */
  function getChangedRows(): Record<string, any>[] {
    return props.data.filter((row) => changedCells.value.has(rowKeyOf(row)))
  }

  function isRowChanged(row: Record<string, any>): boolean {
    return changedCells.value.has(rowKeyOf(row))
  }

  /** 保存成功后调用：清空改动记录（编辑本身不落库，落不落库由页面决定） */
  function resetChanges(): void {
    changedCells.value = new Map()
  }

  /**
   * 回滚一次改动（页面校验失败时用）：把值写回 `oldValue`，并把这一格从改动记录里摘掉
   * —— 同一行其它格的改动不受影响。
   */
  function revertCellChange(payload: { row: Record<string, any>; prop: string; oldValue: unknown }): void {
    payload.row[payload.prop] = payload.oldValue
    const key = rowKeyOf(payload.row)
    const next = new Map(changedCells.value)
    const fields = next.get(key)
    if (!fields) {
      return
    }
    const remaining = new Set(fields)
    remaining.delete(payload.prop)
    if (remaining.size === 0) {
      next.delete(key)
    } else {
      next.set(key, remaining)
    }
    changedCells.value = next
  }

  /* ---- 行右键菜单 ---- */
  /**
   * 右键菜单**只在页面声明了 `#context-menu` 插槽时启用**。
   *
   * 没声明就完全不接管 `contextmenu`（也不 `preventDefault`）：浏览器原生菜单照常弹，
   * 现有页面的行为零变化 —— 这类「全局交互增强」最怕的就是悄悄改了 60 个页面的手感。
   */
  const contextMenuEnabled = computed(() => Boolean(slots['context-menu']))

  const ctxVisible = ref(false)
  /** 用空对象而不是 null 作初始值：插槽类型推导会带上 null，页面每次都要先判空 */
  const ctxRow = ref<Record<string, any>>({})
  const ctxColumn = ref<unknown>(null)
  const ctxIndex = ref(-1)
  const ctxStyle = ref<Record<string, string>>({})

  /** 右键位置（贴边翻转时要用原始坐标重新算，不能用翻转后的值当基准） */
  let ctxPoint = { x: 0, y: 0 }

  function onRowContextmenu(row: Record<string, any>, column: unknown, event: Event): void {
    if (!contextMenuEnabled.value) {
      return
    }
    event.preventDefault()
    const mouse = event as MouseEvent
    ctxRow.value = row
    ctxColumn.value = column
    ctxIndex.value = props.data.indexOf(row)
    ctxPoint = { x: mouse.clientX, y: mouse.clientY }
    ctxStyle.value = { left: `${mouse.clientX}px`, top: `${mouse.clientY}px` }
    ctxVisible.value = true
    void nextTick(placeContextMenu)
  }

  /**
   * 贴边翻转：超出视口右/下边时往回挪，四周至少留 8px。
   *
   * 必须在渲染后量：不同行的菜单项数量不同（有的行没有删除权限），高度也就不同，
   * 按固定估值算会漏掉贴底的情况。
   */
  function placeContextMenu(): void {
    const el = ctxMenuRef.value
    if (!el) {
      return
    }
    const size = el.getBoundingClientRect()
    const placed = clampToViewport(ctxPoint, size, { width: window.innerWidth, height: window.innerHeight })
    ctxStyle.value = { left: `${placed.x}px`, top: `${placed.y}px` }
  }

  function closeContextMenu(): void {
    ctxVisible.value = false
  }

  /**
   * 点任意位置关菜单（含菜单项自身，和系统右键菜单一致）。
   *
   * 用**冒泡阶段**：捕获阶段会在菜单项的 click 之前就关掉菜单，
   * 导致 `@command` 永远收不到。标了 `data-context-keep-open` 的容器（下拉、树）除外。
   */
  function onDocumentClick(event: MouseEvent): void {
    if (!ctxVisible.value) {
      return
    }
    if ((event.target as HTMLElement | null)?.closest('[data-context-keep-open]')) {
      return
    }
    closeContextMenu()
  }

  function onDocumentKeydown(event: KeyboardEvent): void {
    if (ctxVisible.value && event.key === 'Escape') {
      closeContextMenu()
    }
  }

  /** 滚动/缩放后菜单位置就失效了，直接关掉比跟着飘更省事（系统菜单也是这个行为） */
  function onWindowViewportChange(): void {
    if (ctxVisible.value) {
      closeContextMenu()
    }
  }

  useEventListener(document, 'click', onDocumentClick)
  useEventListener(document, 'keydown', onDocumentKeydown)
  useEventListener(window, 'scroll', onWindowViewportChange, { capture: true, passive: true })
  useEventListener(window, 'resize', onWindowViewportChange, { passive: true })
  watch(() => route.fullPath, closeContextMenu)

  /* ---- 筛选方案（工具栏 popover） ---- */
  const filterSchemes = ref<string[]>([])
  const filterHasSaved = ref(false)

  function refreshFilterPanel(): void {
    filterSchemes.value = tableFilter?.listSchemes() ?? []
    filterHasSaved.value = tableFilter?.hasSaved() ?? false
  }

  /** 保存命名方案：返回是否真的保存了（名称为空时子组件不该提示成功） */
  function saveFilterScheme(name: string): void {
    const trimmed = name.trim()
    if (!tableFilter || !trimmed) {
      return
    }
    tableFilter.saveScheme(trimmed)
    refreshFilterPanel()
    ElMessage.success(t('core.table.savedScheme', { name: trimmed }))
  }

  function applyFilterScheme(name: string): void {
    tableFilter?.applyScheme(name)
    refreshFilterPanel()
  }

  function removeFilterScheme(name: string): void {
    tableFilter?.removeScheme(name)
    refreshFilterPanel()
  }

  function clearFilterSaved(): void {
    tableFilter?.clearSaved()
    refreshFilterPanel()
    ElMessage.success(t('core.table.clearedMemory'))
  }

  /**
   * 分页器布局。
   *
   * 页面只给一档可选时隐藏 `sizes`：下拉里只有一项，点了也不会变，纯占位
   * （典型场景：上游固定每页 50 条的接口，页面上配 `:page-sizes="[50]"`）。
   */
  const pagerLayout = computed(() => {
    if (isMobile.value) {
      return 'prev, pager, next'
    }
    return (props.pageSizes ?? []).length > 1
      ? 'total, sizes, prev, pager, next, jumper'
      : 'total, prev, pager, next, jumper'
  })

  /**
   * 分页器尺寸：跟随密度档位 / 窄屏。
   *
   * 用 `size` 而不是 `small` —— 后者从 Element Plus 2.11 起已标记废弃，
   * 控制台会打 `[el-pagination] [API] small is about to be deprecated`。
   */
  const pagerSize = computed<'small' | 'default'>(() =>
    effectiveButtonSize.value === 'small' || isMobile.value ? 'small' : 'default',
  )

  /**
   * 分页器可选的每页条数。
   *
   * 两个约束都来自后端 `PageInput`（`page` / `limit` 的唯一入口）：
   *  - **超过 `MAX_PAGE_SIZE` 的档位没有意义**：后端一律截断到 200，选 500 只会让页数算错；
   *  - **当前 `limit` 必须在列表里**：`ui.page_size` 配成 20 / 25 这种不在默认档位里的值时，
   *    el-pagination 的 sizes 下拉会显示空白（值是有的，只是选项里没有它）。
   */
  const pagerSizes = computed<number[]>(() => {
    const sizes = (props.pageSizes ?? []).filter((size) => size > 0 && size <= MAX_PAGE_SIZE)
    if (sizes.includes(limit.value)) {
      return sizes
    }
    return [...sizes, limit.value].sort((a, b) => a - b)
  })

  /* ---- 列头筛选 ---- */
  /**
   * 筛选值统一存在页面 useTable 的 query 里（`writeFilter` 会落库到筛选方案并触发重新查询），
   * 所以这里只做「读取 → 渲染」与「交互 → 写回」，不自己持有筛选状态。
   * 草稿（`textDraft` / `enumDraft`）只在弹层内有效，点「筛选」才写回。
   */
  const textDraft = reactive<Record<string, string>>({})
  const enumDraft = reactive<Record<string, (string | number)[]>>({})
  /** 日期范围草稿：`[开始, 结束]`，未选时为 null */
  const dateDraft = reactive<Record<string, [string, string] | null>>({})

  /** 传给子组件的稳定分组对象（每次渲染复用同一引用，避免子组件无谓更新） */
  const filterDrafts: FilterDrafts = { text: textDraft, enum: enumDraft, date: dateDraft }

  /*
   * 草稿写入入口。
   *
   * 子组件拿到的 `filterDrafts` / `searchDrafts` 是只读快照：它们通过事件上报改动，
   * 由这里统一写回。之所以不让子组件直接改对象属性 —— 那在 lint 看来是 prop 变异
   * （`vue/no-mutating-props`），而「谁拥有状态、谁改状态」也确实是这套拆分要守住的边界。
   */
  function setFilterDraftText(prop: string, value: string): void {
    textDraft[prop] = value
  }

  function setFilterDraftEnum(prop: string, value: (string | number)[]): void {
    enumDraft[prop] = value
  }

  function setFilterDraftDate(prop: string, value: [string, string] | null): void {
    dateDraft[prop] = value
  }

  /* ---- 日期范围选择器的公共配置（顶部搜索区与列头弹层共用） ---- */

  /**
   * 快捷项：今天 / 昨天 / 近 3·7·15·30 天 / 上周 / 本月 / 上月。
   *
   * 统一走 `composables/useDateShortcuts`（全站同一份口径 + 同一份 i18n 文案），
   * 不再在本组件里另写一套 —— 之前的本地副本把 `now` 算在 computed 求值时，
   * 页面挂到第二天点「今天」会拿到昨天，且少 15 天 / 上周两项。
   */
  const dateShortcuts = useDateShortcuts()

  /**
   * 时间范围筛选统一带时分秒（`YYYY-MM-DD HH:mm:ss`），后端按字符串直接比较，
   * 因此「按天筛选」由快捷项补足 00:00:00 ~ 23:59:59，手动选择也默认落在当天边界。
   */
  const datePickerProps = computed(() => ({
    type: 'datetimerange' as const,
    rangeSeparator: '~',
    startPlaceholder: t('core.table.filterStart'),
    endPlaceholder: t('core.table.filterEnd'),
    valueFormat: 'YYYY-MM-DD HH:mm:ss',
    defaultTime: [new Date(2000, 1, 1, 0, 0, 0), new Date(2000, 1, 1, 23, 59, 59)] as [Date, Date],
    shortcuts: dateShortcuts.value,
    clearable: true,
  }))

  /** 读取某个 query 字段并统一成字符串 */
  function queryValueOf(key: string): string {
    const raw = tableFilter?.readFilter(key)

    return raw === undefined || raw === null ? '' : String(raw)
  }

  /** 当前筛选值（统一成字符串，枚举多值按逗号拼接） */
  function filterValueOf(col: ArtTableColumn): string {
    return queryValueOf(filterKeyOf(col))
  }

  /** 日期范围当前值：两端都空时返回 null，交给 el-date-picker 显示占位 */
  function dateRangeOf(col: ArtTableColumn): [string, string] | null {
    const start = queryValueOf(startKeyOf(col))
    const end = queryValueOf(endKeyOf(col))

    return start === '' && end === '' ? null : [start, end]
  }

  function isFilterActive(col: ArtTableColumn): boolean {
    if (col.filter?.type === 'date') {
      return dateRangeOf(col) !== null
    }

    return filterValueOf(col) !== ''
  }

  /** 是否有任何列筛选生效（空态文案据此区分「没数据」和「筛没了」） */
  const hasActiveFilter = computed(() => props.columns.some((col) => Boolean(col.filter) && isFilterActive(col)))

  /**
   * 一键清空所有列筛选。
   *
   * 用 `writeFilters` 一次性写回，而不是逐个 `resetFilter`：
   * 后者每列都会触发一次重新查询，5 个筛选条件就是 5 个并发请求，
   * 而且先返回的旧结果可能覆盖最后那次的结果。
   */
  function clearAllFilters(): void {
    if (!tableFilter) {
      return
    }
    const fields: Record<string, unknown> = {}
    for (const col of props.columns) {
      if (!col.filter) {
        continue
      }
      if (col.filter.type === 'date') {
        fields[startKeyOf(col)] = ''
        fields[endKeyOf(col)] = ''
      } else {
        fields[filterKeyOf(col)] = ''
      }
    }
    tableFilter.writeFilters(fields)
  }

  /** 候选项（字典列走后端字典，其余读列声明） */
  function optionsOfColumn(col: ArtTableColumn): ArtTableFilterOption[] {
    return optionsOf(col, dictOptions)
  }

  /** 打开弹层时把草稿对齐到当前条件，避免显示上一次的输入 */
  function syncFilterDraft(col: ArtTableColumn): void {
    if (isMultiFilter(col)) {
      enumDraft[col.prop] = enumFilteredValue(col)
    } else if (col.filter?.type === 'date') {
      dateDraft[col.prop] = dateRangeOf(col)
    } else {
      textDraft[col.prop] = filterValueOf(col)
    }
  }

  /** 提交本列筛选并收起弹层：枚举多值按逗号拼接，文本去空格，日期范围批量写起止字段 */
  function applyFilter(col: ArtTableColumn): void {
    if (isMultiFilter(col)) {
      const list = enumDraft[col.prop] ?? []
      tableFilter?.writeFilter(filterKeyOf(col), list.length ? list.join(',') : '')
    } else if (col.filter?.type === 'date') {
      const range = dateDraft[col.prop]
      tableFilter?.writeFilters({
        [startKeyOf(col)]: range?.[0] ?? '',
        [endKeyOf(col)]: range?.[1] ?? '',
      })
    } else {
      tableFilter?.writeFilter(filterKeyOf(col), (textDraft[col.prop] ?? '').trim())
    }
  }

  /** 重置本列筛选（清空该列的查询条件） */
  function resetFilter(col: ArtTableColumn): void {
    if (isMultiFilter(col)) {
      enumDraft[col.prop] = []
    } else if (col.filter?.type === 'date') {
      dateDraft[col.prop] = null
    } else {
      textDraft[col.prop] = ''
    }
    // 日期范围涉及两个字段：统一走批量写入，避免触发两次重新查询
    if (col.filter?.type === 'date') {
      tableFilter?.writeFilters({ [startKeyOf(col)]: '', [endKeyOf(col)]: '' })
    } else {
      tableFilter?.writeFilter(filterKeyOf(col), '')
    }
  }

  /** 枚举多选：把逗号拼接的值还原成选项里的原始值，否则勾选态对不上（数字 vs 字符串） */
  function enumFilteredValue(col: ArtTableColumn): (string | number)[] {
    const raw = filterValueOf(col)
    if (!raw) {
      return []
    }
    const list = optionsOfColumn(col)

    return raw.split(',').map((part) => list.find((o) => String(o.value) === part)?.value ?? part)
  }

  /** 预置草稿，避免 el-select 拿到 undefined（列变化时补建，不覆盖已有输入） */
  function ensureFilterDrafts(): void {
    for (const col of ownColumns.value) {
      if (isMultiFilter(col)) {
        enumDraft[col.prop] ??= enumFilteredValue(col)
      } else if (col.filter?.type === 'date') {
        dateDraft[col.prop] ??= dateRangeOf(col)
      } else if (col.filter) {
        textDraft[col.prop] ??= filterValueOf(col)
      }
    }
  }

  /**
   * 页面声明的列：回收站模式下「操作」列（约定 `slot='action'`）由表格统一接管，故剔除。
   * 列设置面板与筛选草稿预置用的也是它 —— 否则会留下一个「勾了也不显示」的僵尸项。
   */
  const ownColumns = computed(() => (props.recycle ? props.columns.filter((c) => c.slot !== 'action') : props.columns))

  /**
   * 字典列（`filter.type === 'dict'`）的候选项。
   *
   * 声明在这里是有原因的：下面 `ensureFilterDrafts` 会立即求值并走到 `optionsOf()`，
   * 若把 dictOptions 放在搜索区之后声明，那次立即求值会命中 TDZ。拉取失败时留空数组，
   * 下拉为空但不影响其它筛选条件。
   */
  const dictOptions = reactive<Record<string, ArtTableFilterOption[]>>({})

  // 列（含 run-time 切换的列）变化时补齐字典选项；同一字典在 useDict 内部有缓存，不会重复请求
  watch(
    ownColumns,
    (cols) => {
      for (const col of cols) {
        const code = col.filter?.dictType
        if (col.filter?.type !== 'dict' || !code || dictOptions[col.prop]?.length) {
          continue
        }
        void loadDictOptions(code).then((list) => {
          dictOptions[col.prop] = list
        })
      }
    },
    { immediate: true },
  )

  // 列声明后立刻预置筛选草稿（声明顺序上必须在 ownColumns 之后）
  watch(ownColumns, ensureFilterDrafts, { immediate: true })

  /* ---- 顶部搜索区（按列的 filter 配置自动生成） ---- */
  /**
   * 折叠时保留的搜索项数量，可用 `searchLimit` 覆盖；超出部分点「展开」才显示。
   *
   * 手机端收到 2 项：窄屏下一个搜索项就占满一整行（见样式段的 @media），
   * 默认展示 4 项会让搜索卡本身占掉小半屏 —— 而它只是「表格上方的一块表单」。
   * 其余条件仍可点「展开」查看，已生效的条件也会优先顶到前 2 位（见 visibleSearchColumns）。
   */
  const SEARCH_COLLAPSE_LIMIT = computed(() =>
    isMobile.value ? Math.min(2, props.searchLimit ?? 4) : (props.searchLimit ?? 4),
  )

  const searchExpanded = ref(false)

  /** 参与顶部搜索的列：声明了 filter 的列即搜索项，列变了搜索项跟着变 */
  const searchColumns = computed(() => ownColumns.value.filter((col) => col.filter))

  /**
   * 折叠状态下实际渲染的搜索项：**已生效的条件优先**，用空条件补足到 N 项。
   *
   * 这样既不会把有值的条件藏起来（用户会以为筛选没生效），也不会因为条件生效
   * 而让搜索区"多冒出一行"—— 折叠时永远是固定的 N 项，生效项顶替空项的位置。
   * 生效条件超过 N 项时按原顺序截断，其余仍可通过「展开」查看。
   */
  const visibleSearchColumns = computed(() => {
    if (searchExpanded.value) {
      return searchColumns.value
    }
    const active = searchColumns.value.filter((col) => isFilterActive(col))
    const rest = searchColumns.value.filter((col) => !isFilterActive(col))

    return [...active, ...rest].slice(0, SEARCH_COLLAPSE_LIMIT.value)
  })

  /**
   * 顶部搜索草稿：与列头筛选的草稿分开存，输入过程中不触发请求，
   * 点「查询」才把全部字段一次性写回 query（只重新查询一次）。
   */
  const searchText = reactive<Record<string, string>>({})
  const searchEnum = reactive<Record<string, (string | number)[]>>({})
  /** 日期范围草稿：`[开始, 结束]`，未选时为 null */
  const searchDate = reactive<Record<string, [string, string] | null>>({})

  /** 传给搜索区子组件的稳定分组对象 */
  const searchDrafts: FilterDrafts = { text: searchText, enum: searchEnum, date: searchDate }

  function setSearchDraftText(prop: string, value: string): void {
    searchText[prop] = value
  }

  function setSearchDraftEnum(prop: string, value: (string | number)[]): void {
    searchEnum[prop] = value
  }

  function setSearchDraftDate(prop: string, value: [string, string] | null): void {
    searchDate[prop] = value
  }

  /** 当前筛选条件的指纹：query 或列声明变化时重新对齐草稿 */
  const searchSignature = computed(() =>
    searchColumns.value
      .map((col) =>
        col.filter?.type === 'date'
          ? `${queryValueOf(startKeyOf(col))}~${queryValueOf(endKeyOf(col))}`
          : filterValueOf(col),
      )
      .join('|'),
  )

  /** 把草稿对齐到当前 query —— 列头筛选、筛选方案、查询/重置后都会走这里 */
  function syncSearchDraft(): void {
    for (const col of searchColumns.value) {
      if (isMultiFilter(col)) {
        searchEnum[col.prop] = enumFilteredValue(col)
      } else if (col.filter?.type === 'date') {
        searchDate[col.prop] = dateRangeOf(col)
      } else {
        searchText[col.prop] = filterValueOf(col)
      }
    }
  }

  // 声明顺序上必须在 searchColumns / query 之后
  watch(searchSignature, syncSearchDraft, { immediate: true })

  /** 提交顶部搜索：所有筛选字段一次性写回 query */
  function submitSearch(): void {
    const fields: Record<string, unknown> = {}
    for (const col of searchColumns.value) {
      if (isMultiFilter(col)) {
        const list = searchEnum[col.prop] ?? []
        fields[filterKeyOf(col)] = list.length ? list.join(',') : ''
      } else if (col.filter?.type === 'date') {
        const range = searchDate[col.prop]
        fields[startKeyOf(col)] = range?.[0] ?? ''
        fields[endKeyOf(col)] = range?.[1] ?? ''
      } else {
        fields[filterKeyOf(col)] = (searchText[col.prop] ?? '').trim()
      }
    }
    tableFilter?.writeFilters(fields)
  }

  /** 重置顶部搜索：清空全部筛选字段（列头筛选的勾选与高亮同步清掉） */
  function resetSearch(): void {
    const fields: Record<string, unknown> = {}
    for (const col of searchColumns.value) {
      if (col.filter?.type === 'date') {
        fields[startKeyOf(col)] = ''
        fields[endKeyOf(col)] = ''
      } else {
        fields[filterKeyOf(col)] = ''
      }
    }
    tableFilter?.writeFilters(fields)
    syncSearchDraft()
  }

  function toggleSearchExpanded(): void {
    searchExpanded.value = !searchExpanded.value
  }

  /* ---- 列宽记忆 + 列设置 ----
   * 实现分别在 `composables/useColumnWidths` 与 `composables/useColumnSettings`：
   * 这里只负责把「当前页标识 / 列定义 / 排序控制器」传进去，再把返回值接到模板。
   */
  function storageId(): string {
    return props.storageKey || route.path
  }

  const { columnWidths, onHeaderDragend, resetWidths } = useColumnWidths(storageId, () => props.columns)

  const columnSettings = useColumnSettings({
    columns: ownColumns,
    storageId,
    defaultHidden: () => props.defaultHidden ?? [],
    defaultSort: () => props.defaultSort,
    sort: () => tableSort,
    resetWidths,
  })

  const {
    effectiveDefaultSort,
    visibleColumns,
    summaryHiddenColumns,
    isPrivacyEnabled,
    isSortEnabled,
    columnDialogVisible,
    openColumnDialog,
  } = columnSettings

  /**
   * 可见列集合的指纹，作为 el-table 的 key。
   *
   * el-table 的列是在子组件挂载时注册的，动态增删列在部分版本下不会重算列宽与布局，
   * 表现就是「勾了列设置但表格没变」。用 key 强制重挂载最稳妥，
   * 列设置属于低频操作，重挂载代价可以接受。
   * 指纹里带**顺序**，所以拖拽排序后也会重挂载，列宽与固定列重新计算。
   */
  const columnKey = computed(
    () =>
      // 排序 / 隐私开关也进指纹：`sortable` 与 `class-name` 都是在列注册时读取的
      visibleColumns.value
        .map((c) => `${c.prop}${isSortEnabled(c) ? ':sort' : ''}${isPrivacyEnabled(c) ? ':private' : ''}`)
        .join('|') +
      // 展开列同样是挂载时注册的结构列：开关状态变化也要触发重挂载
      (props.expand ? '|expand' : ''),
  )

  /* ---- 固定列 / 操作列：按真实内容自适应列宽 ----
   *
   * 【为什么需要】操作列宽度一直是按中文字数手工估的（`width: 100 / 140 / 170`），
   * 换成英文（`Edit` / `Delete permanently` / `Reset password`）实际要宽得多，
   * 多出来的部分被单元格的 `overflow: hidden` 直接裁掉，看起来像按钮缺了一半。
   * 语言、权限（按钮增减）、行内内容都会影响所需宽度，靠手写常量永远估不准。
   *
   * 【做法】渲染完成后量一次真实内容宽度（表头 + 当前所有行的单元格），直接写回列宽
   * —— 页面声明的 `width` 只在「还没量」时用作首帧兜底，**不当下限**：
   * 否则中文估算值偏大时（如 crontab 操作列写死 240、实际只要 200）会永远压不下去，
   * 看起来像自适应根本没生效。下限只认 `minWidth`。列宽变化由 el-table 自己监听
   * `width` 后重排（`scheduleLayout`），不需要重挂载表格。
   *
   * 【为什么不直接量表格里的单元格】表格里的内容已经被当前列宽挤压 / 换行过，
   * 量到的是「挤完之后的宽度」。所以把单元格整体克隆到离屏容器、放开换行再量。
   */

  /** 量宽结果：`prop → px`。没有记录的列仍走列定义里的 `width` */
  const fitWidths = ref<Record<string, number>>({})

  /** 需要量宽的列：key（写回 fitWidths 用）+ 单元格标记类名 + 宽度下限 */
  const fitTargets = computed(() => {
    const targets: { key: string; cls: string; min: number }[] = []
    for (const col of visibleColumns.value) {
      if (!isFitWidth(col)) {
        continue
      }
      /*
       * 下限取 `minWidth`，**不取 `width`**：页面写的 `width` 是按中文字数手工估的常量，
       * 正是这次要替掉的东西。继续把它当下限，就会出现「量出来 200，但列宽还是 240」
       * —— 看起来像自适应没生效（`/cccms/crontab` 的操作列就是这种情况）。
       * `width` 仍然有用：量宽完成前先按它渲染，避免首帧跳一下。
       */
      targets.push({ key: col.prop, cls: fitClassOf(col.prop), min: declaredMinWidthOf(col) })
    }
    if (props.recycle) {
      targets.push({ key: RECYCLE_FIT_KEY, cls: fitClassOf(RECYCLE_FIT_KEY), min: FIT_MIN_WIDTH })
    }

    return targets
  })

  /** 离屏容器：挂在 el-table 内部，字号 / CSS 变量与单元格完全一致 */
  let measureHostEl: HTMLElement | null = null

  function ensureMeasureHost(): HTMLElement | null {
    const tableEl = tableRef.value?.$el as HTMLElement | undefined
    if (!tableEl) {
      return null
    }
    if (measureHostEl?.isConnected) {
      return measureHostEl
    }
    const host = document.createElement('div')
    host.setAttribute('aria-hidden', 'true')
    // fixed + 移出视口：不参与布局、不撑出滚动条
    host.style.cssText = 'position:fixed;top:-9999px;left:-9999px;visibility:hidden;pointer-events:none;'
    tableEl.appendChild(host)
    measureHostEl = host

    return host
  }

  /**
   * 量一个单元格（`th` / `td`）内容的自然宽度。
   *
   * 三个关键点：
   *  1. **连 `th` / `td` 一起克隆**，不能只克隆里面的 `.cell` ——
   *     `td.art-action-cell .cell { gap: 6px }`、`.el-button + .el-button { margin: 0 }`
   *     这类规则靠祖先结构匹配，只克隆 `.cell` 会丢掉它们，量出来的宽度和实际排版对不上；
   *  2. 克隆体上的 `.cell` 重置成 `inline-flex + nowrap`，内容不再被列宽压缩 / 换行；
   *  3. 后代统一 `flex: 0 0 auto` —— 列头标题写的是 `flex: 1`（basis 为 0），
   *     不重置的话量出来是 0，表头文字宽度就丢了。
   */
  function naturalWidthOf(cellEl: HTMLElement, host: HTMLElement): number {
    const clone = cellEl.cloneNode(true) as HTMLElement
    clone.style.cssText = 'display:block;width:max-content;min-width:0;max-width:none;padding:0;border:0;'
    const cell = clone.querySelector('.cell') as HTMLElement | null
    if (!cell) {
      return 0
    }
    cell.style.cssText =
      'display:inline-flex;flex-wrap:nowrap;width:auto;min-width:0;max-width:none;white-space:nowrap;'
    clone.querySelectorAll<HTMLElement>('.cell *').forEach((node) => {
      node.style.flex = '0 0 auto'
    })
    host.replaceChildren(clone)

    return cell.getBoundingClientRect().width
  }

  async function measureFitColumns(): Promise<void> {
    const targets = fitTargets.value
    if (!targets.length) {
      return
    }
    /*
     * 没有行就不量：此时只能量到表头（「操作」/ Actions 才几十像素），
     * 会把固定列瞬间压窄、等数据回来再撑开，看起来像闪了一下。
     * 保留页面声明的宽度，等有数据了再按真实内容定宽。
     */
    if (props.data.length === 0) {
      return
    }
    // 等本次渲染落到 DOM 上（列变化时 el-table 会重挂载，量之前必须有单元格）
    await nextTick()
    const tableEl = tableRef.value?.$el as HTMLElement | undefined
    const host = ensureMeasureHost()
    if (!tableEl || !host) {
      return
    }

    const next: Record<string, number> = {}
    for (const target of targets) {
      let width = 0
      // th / td 都量：表头（含排序箭头、筛选图标）也不能被裁
      const cells = tableEl.querySelectorAll<HTMLElement>(`th.${target.cls},td.${target.cls}`)
      const count = Math.min(cells.length, MAX_MEASURE_CELLS)
      for (let i = 0; i < count; i += 1) {
        width = Math.max(width, naturalWidthOf(cells[i], host))
      }
      next[target.key] = Math.max(target.min, Math.ceil(width) + FIT_GUTTER)
    }
    host.replaceChildren()

    // 宽度没变就不写回：避免数据微调（如行内编辑）也触发一次全表重排
    if (JSON.stringify(fitWidths.value) !== JSON.stringify(next)) {
      fitWidths.value = next
    }
  }

  // 表头文案（切语言）、数据（行的按钮 / 文案变化）、列集合、密度都会改变所需宽度
  watch([columnKey, () => props.columns, () => props.data, locale, effectiveSize], () => {
    void measureFitColumns()
  })

  onMounted(() => {
    void measureFitColumns()
    // 图标字体（remixicon）没就绪时量到的宽度偏窄，加载完成后补量一次
    if (document.fonts && document.fonts.status !== 'loaded') {
      document.fonts.ready.then(() => void measureFitColumns()).catch(() => undefined)
    }
  })

  /**
   * 表格从「隐藏」变「可见」时补量一次。
   *
   * 典型场景是 el-tabs：非激活页签里的表格照样挂载，但容器宽度为 0，
   * 量出来全是 0（回落到列定义宽度）。切到该页签后没有数据 / 列变化，
   * 也就不会再有量宽时机，英文下同样会被裁。
   */
  let lastTableWidth = 0

  useResizeObserver(
    () => tableRef.value?.$el as HTMLElement | undefined,
    (entries) => {
      const width = Math.round(entries[0]?.contentRect.width ?? 0)
      // 只在 0 → 非 0 的那一次补量，正常拖动改窗口大小不必反复量
      if (width > 0 && lastTableWidth === 0) {
        void measureFitColumns()
      }
      lastTableWidth = width
    },
  )

  /**
   * 树表「按行默认展开」：`default-expand-all` 只有全开 / 全关两档，
   * 传函数时只能等渲染完再逐行 `toggleRowExpansion`。
   *
   * 触发时机只有两个：数据换了（重新查询 / 过滤）、表格因列变化重挂载（展开状态会丢）。
   * 不监听用户操作，所以手动展开收起的结果不会被它顶回去。
   */
  async function syncTreeExpansion(): Promise<void> {
    const expand = props.treeExpand
    if (!props.tree || typeof expand !== 'function') {
      return
    }
    // 等 el-table 按新数据重建 treeData（内部按 key 记录展开态），否则 toggle 会被覆盖
    await nextTick()
    const table = tableRef.value
    if (!table) {
      return
    }
    for (const { row, expanded } of treeExpandPlan(props.data, expand)) {
      table.toggleRowExpansion(row, expanded)
    }
  }

  watch([() => props.data, columnKey], () => void syncTreeExpansion(), { immediate: true })

  /* ---- 底部汇总行（按列的「汇总展示」开关过滤） ---- */
  /** 页面提供了汇总来源（方法或按列取值）才谈得上展示汇总 */
  const summaryEnabled = computed(() => props.summaryMethod !== undefined || props.summaryData !== undefined)

  /** 一列都没勾「汇总展示」时整个汇总行收起，与「清空」的语义一致 */
  const showSummary = computed(
    () => summaryEnabled.value && ownColumns.value.some((col) => !summaryHiddenColumns.value.includes(col.prop)),
  )

  /**
   * 包装页面的汇总来源，把未勾选「汇总展示」的列置空。
   *
   * 第一个单元格固定留空 —— el-table 会用 `sum-text` 覆盖它。
   * 汇总值仍由页面（后端）提供，组件只做「显示 / 不显示」的过滤。
   */
  function resolvedSummaryMethod(param: { columns: any[]; data: any[] }): string[] {
    const base = props.summaryMethod?.(param) ?? []
    /*
     * 展开行开启时，第 0 格是 type="expand" 的结构列：不参与汇总，
     * 「汇总」文案顺延到第一个真实列上（页面的 summaryMethod 拿到的 columns 已含展开列，
     * 它只按 prop 取值、不受位置影响）。
     */
    const expandOffset = props.expand ? 1 : 0

    return param.columns.map((column, index) => {
      if (index === 0 && props.expand) {
        return ''
      }
      if (index === expandOffset) {
        // 传了自定义 summaryMethod 时 el-table **不会**再用 sum-text，标签得由这里给
        return base[0] || props.summaryText || t('core.table.summary')
      }
      const prop = String(column?.property ?? '')
      if (!prop || summaryHiddenColumns.value.includes(prop)) {
        return ''
      }
      const value = props.summaryData?.[prop]
      if (value !== undefined) {
        return String(value)
      }

      return base[index] ?? ''
    })
  }

  /**
   * 行序号：跨页连续（`(页码-1) * 每页条数 + 行号 + 1`）。
   *
   * 树表没有分页，`page` / `limit` 由 useTable 注入时恒为 1 / 树节点总数，
   * 这里的算法对两种情况都成立。
   */
  function rowIndex(index: number): number {
    return (page.value - 1) * limit.value + index + 1
  }

  function columnProps(col: ArtTableColumn): Record<string, unknown> {
    // 序号列交给 el-table 自己的 type="index"，单元格内容不可复制、不参与隐私遮罩
    if (col.type === 'index') {
      return {
        type: 'index',
        index: rowIndex,
        label: col.label,
        width: col.width ?? 60,
        align: col.align ?? 'center',
        fixed: col.fixed,
      }
    }

    const out: Record<string, unknown> = {
      prop: col.prop,
      label: col.label,
      align: col.align ?? 'left',
      headerAlign: col.align ?? 'left',
      showOverflowTooltip: col.showOverflowTooltip ?? true,
    }
    // 列宽优先级：用户拖拽 > 量出来的实际宽度 > 列定义里声明的宽度
    const savedWidth = columnWidths.value[col.prop]
    const fittedWidth = fitWidths.value[col.prop]
    if (savedWidth) {
      out.width = savedWidth
    } else if (fittedWidth) {
      out.width = fittedWidth
    } else if (col.width !== undefined) {
      out.width = col.width
    }
    if (col.minWidth !== undefined) {
      out.minWidth = col.minWidth
    }
    if (col.fixed !== undefined) {
      out.fixed = col.fixed
    }
    if (col.sortable === 'custom') {
      // 服务端排序：由列设置的开关决定表头是否出现排序箭头
      out.sortable = isSortEnabled(col) ? 'custom' : false
    } else if (col.sortable !== undefined) {
      out.sortable = col.sortable
    }
    if (col.formatter !== undefined) {
      out.formatter = col.formatter
    }
    // 隐私遮罩：给正文单元格打标，内容默认隐藏、悬停才显示（见样式）
    const cellClasses: string[] = []
    const headClasses: string[] = []
    if (isPrivacyEnabled(col)) {
      cellClasses.push('art-private-cell')
    }
    // 列筛选（枚举 / 文本）统一由 #header 插槽自绘，不使用 el-table 原生 filters
    if (col.filter) {
      // 表头打标：排序箭头与筛选图标的单行排布只作用于这类表头（见样式）
      headClasses.push('art-table-head--filter')
    }
    // 页面自绘列头：默认的 .cell 会裁剪溢出内容（下拉框 / 多行排版会被切掉），单独打标放开
    if (col.headerSlot) {
      headClasses.push('art-table-head--slot')
    }
    /*
     * 操作列（右侧固定）统一居中 + 允许换行。
     *
     * 按钮个数随权限变化（少一个「删除」右边就空一截），左对齐时这截空白永远不整齐；
     * 这里把对齐和排版规则收在表格组件里，页面不用逐列声明 `align: 'center'`。
     * 列宽由上面的自适应负责（`fitWidth`），内容放不下时优先加宽，而不是把按钮裁掉。
     */
    if (col.slot === 'action') {
      out.align = 'center'
      out.headerAlign = 'center'
      out.showOverflowTooltip = false
      cellClasses.push('art-action-cell')
      headClasses.push('art-action-head')
    }
    // 自适应列宽：给 th / td 打标，量宽时按类名取单元格（见 measureFitColumns）
    if (isFitWidth(col)) {
      const marker = fitClassOf(col.prop)
      cellClasses.push(marker)
      headClasses.push(marker)
    }
    if (cellClasses.length) {
      out['class-name'] = cellClasses.join(' ')
    }
    if (headClasses.length) {
      out['label-class-name'] = headClasses.join(' ')
    }

    return out
  }

  /* ---- 隐私列的触屏形态：点击展开 ---- */
  /**
   * 隐私列在桌面是「悬停单元格才显示内容」（`.art-private-cell:hover`）。
   * 触屏上没有 hover，那套规则等于让这一列**永远只有一个眼睛图标** —— 数据直接读不到。
   *
   * 触屏设备上改成「内容模糊 + 点击展开」，状态记在 `rowKey::prop` 上：
   * 用 `cell-class-name` 把类挂到单元格（而不是直接改 DOM），换页/换数据时清空即可。
   */
  const revealedCells = ref<Set<string>>(new Set())

  function privateKeyOf(row: Record<string, any>, prop: string): string {
    return `${String(rowKeyOf(row))}::${prop}`
  }

  /** 该字段是否配置成「隐私遮罩」列（同一个判断同时供 class 与点击使用，避免两处逻辑漂移） */
  function isPrivateProp(prop: string): boolean {
    if (!prop) {
      return false
    }
    const col = ownColumns.value.find((item) => item.prop === prop)

    return Boolean(col && isPrivacyEnabled(col))
  }

  function cellClassName({ row, column }: { row: Record<string, any>; column: { property?: string } }): string {
    const prop = String(column?.property ?? '')
    if (!isTouch.value || !isPrivateProp(prop)) {
      return ''
    }

    return revealedCells.value.has(privateKeyOf(row, prop)) ? 'is-revealed' : ''
  }

  function onCellClick(row: Record<string, any>, column: { property?: string }): void {
    // 桌面维持 hover 语义（点击不参与），避免改变现有用户的操作习惯
    if (!isTouch.value) {
      return
    }
    const prop = String(column?.property ?? '')
    if (!isPrivateProp(prop)) {
      return
    }
    const key = privateKeyOf(row, prop)
    const next = new Set(revealedCells.value)
    if (next.has(key)) {
      next.delete(key)
    } else {
      next.add(key)
    }
    revealedCells.value = next
  }

  // 换页 / 重新查询后行对象可能被替换，展开状态留着会串到新数据的同 id 行上
  watch(
    () => props.data,
    () => {
      if (revealedCells.value.size) {
        revealedCells.value = new Set()
      }
    },
  )

  /* ---- 分页 / 选择 / 排序 ---- */
  function onCurrentChange(value: number): void {
    page.value = value
    emit('page-change', value)
  }

  function onSizeChange(value: number): void {
    limit.value = value
    emit('size-change', value)
  }

  function onSelectionChange(rows: any[]): void {
    // 回收站模式的批量按钮需要知道勾了几条
    selected.value = rows
    emit('selection-change', rows)
  }

  /**
   * 记录「来自表头点击」的最后一次排序，供下方 watcher 辨别改动来源：
   * 表头点击时 el-table 自己已经更新了箭头，不需要再调一次 `sort()`。
   */
  let lastTableSortKey = ''

  function sortKeyOf(value: { prop: string; order: string } | null | undefined): string {
    return value ? `${value.prop}|${value.order}` : ''
  }

  function onSortChange(payload: { prop: string | null; order: string | null }): void {
    // 页面用 useTable 时自动接管：写状态 → 回第 1 页 → 重新请求（页面零接线）
    if (tableSort) {
      const order = payload.order === 'ascending' ? 'asc' : payload.order === 'descending' ? 'desc' : ''
      lastTableSortKey = sortKeyOf(payload.prop && order ? { prop: payload.prop, order } : null)
      tableSort.writeSort(payload.prop ?? '', order)
    }
    // 未用 useTable 的页面保持原有事件契约，自行监听处理
    emit('sort-change', { prop: payload.prop ?? '', order: payload.order })
  }

  // 排序状态被「外部」改动（载入筛选方案 / 重置 / 列设置清空排序）时，同步表头箭头
  watch(
    () => tableSort?.sort.value,
    (value) => {
      if (sortKeyOf(value) === lastTableSortKey) {
        return
      }
      lastTableSortKey = sortKeyOf(value)
      const table = tableRef.value
      if (!table) {
        return
      }
      if (!value) {
        table.clearSort()

        return
      }
      table.sort(value.prop, value.order === 'asc' ? 'ascending' : 'descending')
    },
  )

  /* ---- 工具栏「筛选方案」是否需要入口 ---- */
  /** 页面没用 useTable（如纯树表）时为 false，入口整体不渲染 */
  const schemeEnabled = computed(() => Boolean(tableFilter))

  return {
    // 断点 / 尺寸
    isMobile,
    effectiveSize,
    effectiveButtonSize,
    tableHeight,
    onDensityChange,
    // 表格实例 / 全屏
    tableRef,
    isFullscreen,
    toggleFullscreen,
    clearSelection,
    // 选择 / 分页 / 排序
    selected,
    onSelectionChange,
    pagerLayout,
    pagerSize,
    pagerSizes,
    onCurrentChange,
    onSizeChange,
    onSortChange,
    // 列（渲染 + 列设置）
    ownColumns,
    visibleColumns,
    columnKey,
    columnProps,
    effectiveDefaultSort,
    onHeaderDragend,
    columnWidths,
    fitWidths,
    columnSettings,
    columnDialogVisible,
    openColumnDialog,
    // 汇总
    summaryEnabled,
    showSummary,
    resolvedSummaryMethod,
    // 行内编辑
    isEditingCell,
    isEditReadonly,
    editingValue,
    setEditingValue,
    startEdit,
    commitEdit,
    cancelEdit,
    getChangedRows,
    isRowChanged,
    resetChanges,
    revertCellChange,
    cellText,
    // 右键菜单
    ctxVisible,
    ctxRow,
    ctxColumn,
    ctxIndex,
    ctxMenuRef,
    ctxStyle,
    onRowContextmenu,
    closeContextMenu,
    // 隐私列
    cellClassName,
    onCellClick,
    // 筛选（列头 + 空态）
    dictOptions,
    datePickerProps,
    filterDrafts,
    setFilterDraftText,
    setFilterDraftEnum,
    setFilterDraftDate,
    isFilterActive,
    optionsOfColumn,
    syncFilterDraft,
    applyFilter,
    resetFilter,
    hasActiveFilter,
    clearAllFilters,
    // 搜索区
    searchColumns,
    visibleSearchColumns,
    SEARCH_COLLAPSE_LIMIT,
    searchExpanded,
    toggleSearchExpanded,
    searchDrafts,
    setSearchDraftText,
    setSearchDraftEnum,
    setSearchDraftDate,
    submitSearch,
    resetSearch,
    // 筛选方案（工具栏）
    schemeEnabled,
    filterSchemes,
    filterHasSaved,
    refreshFilterPanel,
    saveFilterScheme,
    applyFilterScheme,
    removeFilterScheme,
    clearFilterSaved,
    // 回收站权限
    recycleAuth,
  }
}

export type ArtTableApi = ReturnType<typeof useArtTable>
