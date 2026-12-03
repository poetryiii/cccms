/**
 * ArtTable 的「列设置」全套状态：显隐 / 顺序 / 汇总展示 / 列头排序 / 隐私遮罩。
 *
 * 从组件里抽出来的原因：它约占 `ArtTable` 脚本的三分之一（草稿态、持久化、
 * 与 `useTable` 排序的联动），却和表格渲染没有任何耦合 —— 组件只负责把 ref 和事件接进模板。
 *
 * 持久化约定（按页面，键前缀带版本号，升版本可让旧缓存一次性失效）：
 *   - `cccms_table_hidden:v2:`   隐藏的列
 *   - `cccms_table_order:v2:`    拖拽后的列顺序
 *   - `cccms_table_summary:v1:`  汇总行里不展示的列
 *   - `cccms_table_sortable:v1:` 被关掉列头排序的列
 *   - `cccms_table_privacy:v2:`  开启隐私遮罩的列
 */
import { computed, ref, watch, type ComputedRef } from 'vue'
import type { TableSortController } from '@/composables/useTable'
import type { ArtTableColumn } from '@/types/table'

const HIDDEN_PREFIX = 'cccms_table_hidden:v2:'
/*
 * v2：旧版把「记录里没有的列」一律追加到末尾，而顺序记录按 `storageId` 共享，
 * `/demo/consume` 这类页面一个标识下挂了账户 / 项目 / 单元三套列 ——
 * 别的层独有的列（项目名 / 单元名）被写到了末尾，点过「确定」后就成了该层的顺序记录。
 *
 * 这种记录里的列「存在、但位置是错的」，按声明位置补位的算法救不回来
 * （记录里已经有的列一律按记录落位），表现就是刷新也回不来、只能去列设置点重置。
 * 升版本让这批脏记录一次性失效，回到代码里声明的默认顺序。
 */
const ORDER_PREFIX = 'cccms_table_order:v2:'
const SUMMARY_PREFIX = 'cccms_table_summary:v1:'
const SORTABLE_PREFIX = 'cccms_table_sortable:v1:'
// v2：新增「列级默认隐私」，旧缓存里的空数组会把新默认值压掉，升版本让其一次性生效
const PRIVACY_PREFIX = 'cccms_table_privacy:v2:'

export interface ColumnSettingsOptions {
  /** 本表实际渲染的列（回收站模式下已过滤掉操作列） */
  columns: ComputedRef<ArtTableColumn[]>
  /** 当前页面的存储标识（通常是 `storageKey || route.path`） */
  storageId: () => string
  /** 组件 props 上声明的默认隐藏列 */
  defaultHidden: () => string[]
  /** 组件 props 上声明的初始排序 */
  defaultSort: () => { prop: string; order: 'ascending' | 'descending' } | undefined
  /** 页面的排序控制器（`useTable` 注入，可能没有） */
  sort: () => TableSortController | null
  /** 清空自定义列宽（「重置列宽 / 全部重置」确定时调用） */
  resetWidths: () => void
}

export function useColumnSettings(options: ColumnSettingsOptions) {
  const { columns, storageId, defaultHidden, defaultSort, sort, resetWidths } = options

  /**
   * 读一份列设置记录；`null` 表示「用户从未设置过」。
   *
   * 必须区分「没存过」和「存的是空数组」：后者是用户的真实选择（例如全部显示 / 全部不汇总），
   * 若按「空即未设置」处理，用户每次刷新都会被打回页面默认值。
   */
  function readStoredList(prefix: string): string[] | null {
    try {
      const raw = localStorage.getItem(prefix + storageId())
      if (raw === null) {
        return null
      }
      const parsed: unknown = JSON.parse(raw)
      return Array.isArray(parsed) ? parsed.filter((item): item is string => typeof item === 'string') : null
    } catch {
      // 解析异常时回落到默认值
      return null
    }
  }

  function writeStoredList(prefix: string, value: string[]): void {
    try {
      localStorage.setItem(prefix + storageId(), JSON.stringify(value))
    } catch {
      // localStorage 不可用时忽略
    }
  }

  /** 页面声明的默认隐藏列：组件级 `defaultHidden` + 列级 `defaultShow: false`（取并集，锁定列永远可见） */
  const defaultHiddenColumns = computed(() => {
    const declared = columns.value.filter((col) => col.defaultShow === false && !col.lockVisible).map((col) => col.prop)

    return [...new Set([...defaultHidden(), ...declared])]
  })
  /** 隐藏列：页面声明了「默认隐藏」时以它为准；用户动过列设置后，本地记录优先 */
  const hiddenColumns = ref<string[]>(readStoredList(HIDDEN_PREFIX) ?? [...defaultHiddenColumns.value])
  /** 拖拽排序后的列顺序（只存 prop，页面后续新增的列自动追加到末尾） */
  const columnOrder = ref<string[]>(readStoredList(ORDER_PREFIX) ?? [])
  /** 汇总行里**不展示**的列（空数组 = 全部展示，列设置里勾掉哪列就记哪列） */
  const summaryHiddenColumns = ref<string[]>(readStoredList(SUMMARY_PREFIX) ?? [])
  /** 用户关掉列头排序的列（空数组 = 页面声明 `sortable: 'custom'` 的列全部开启） */
  const sortDisabledColumns = ref<string[]>(readStoredList(SORTABLE_PREFIX) ?? [])
  /** 页面在列定义里声明的默认隐私列（锁定列不参与，避免把操作按钮藏起来） */
  const defaultPrivacyColumns = computed(() =>
    columns.value.filter((col) => col.defaultPrivacy && !col.lockVisible).map((col) => col.prop),
  )
  /** 开启隐私遮罩的列：页面声明的 `defaultPrivacy` 为默认值，用户动过隐私开关后以本地记录为准 */
  const privacyColumns = ref<string[]>(readStoredList(PRIVACY_PREFIX) ?? [...defaultPrivacyColumns.value])

  watch(columns, () => {
    hiddenColumns.value = readStoredList(HIDDEN_PREFIX) ?? [...defaultHiddenColumns.value]
    columnOrder.value = readStoredList(ORDER_PREFIX) ?? []
    summaryHiddenColumns.value = readStoredList(SUMMARY_PREFIX) ?? []
    sortDisabledColumns.value = readStoredList(SORTABLE_PREFIX) ?? []
    privacyColumns.value = readStoredList(PRIVACY_PREFIX) ?? [...defaultPrivacyColumns.value]
  })

  function persistHidden(): void {
    writeStoredList(HIDDEN_PREFIX, hiddenColumns.value)
  }

  function persistOrder(): void {
    writeStoredList(ORDER_PREFIX, columnOrder.value)
  }

  function persistSummary(): void {
    writeStoredList(SUMMARY_PREFIX, summaryHiddenColumns.value)
  }

  function persistSortable(): void {
    writeStoredList(SORTABLE_PREFIX, sortDisabledColumns.value)
  }

  function persistPrivacy(): void {
    writeStoredList(PRIVACY_PREFIX, privacyColumns.value)
  }

  /** 列是否开启隐私遮罩（操作列等锁定列不参与，避免把按钮藏起来） */
  function isPrivacyEnabled(col: ArtTableColumn): boolean {
    return !col.lockVisible && privacyColumns.value.includes(col.prop)
  }

  /**
   * 列是否**具备**服务端排序能力：由页面在列配置里声明 `sortable: 'custom'`。
   *
   * 计算列（分类名、统计数、拼接文案等）没有对应的库列，页面不会声明，
   * 列设置里的排序勾选框因此是灰色的 —— 避免「勾了但后端只能忽略」。
   */
  function isServerSortable(col: ArtTableColumn): boolean {
    return col.sortable === 'custom'
  }

  /** 列头排序是否被用户开启（页面声明了能力，且用户没在列设置里关掉） */
  function isSortEnabled(col: ArtTableColumn): boolean {
    return isServerSortable(col) && !sortDisabledColumns.value.includes(col.prop)
  }

  /** 恢复的记忆排序 → el-table 的 default-sort（只决定表头箭头初始状态） */
  const effectiveDefaultSort = computed(() => {
    const state = sort()?.sort.value
    if (state) {
      return { prop: state.prop, order: state.order === 'asc' ? ('ascending' as const) : ('descending' as const) }
    }

    return defaultSort()
  })

  /** prop → 列定义：弹窗与排序都按 prop 索引，列被页面删掉后不会留下僵尸行 */
  const columnMap = computed(() => new Map(columns.value.map((col) => [col.prop, col])))

  /**
   * 兜底：记忆的排序如果落在「被关掉排序 / 已隐藏 / 已不存在」的列上，就清掉。
   *
   * 正常情况下列设置点「确定」时已经清过了，这里防的是历史快照或命名方案里的脏数据 ——
   * 否则会出现「表头没有箭头，数据却按某列排着」的鬼状态。
   *
   * 注意 `immediate: true` 会在 setup 阶段同步执行，所以必须放在 `columnMap` 声明之后。
   */
  watch(
    [() => sort()?.sort.value, sortDisabledColumns, hiddenColumns],
    () => {
      const current = sort()?.sort.value
      if (!current) {
        return
      }
      const col = columnMap.value.get(current.prop)
      if (!col || hiddenColumns.value.includes(current.prop) || !isSortEnabled(col)) {
        sort()?.writeSort('', '')
      }
    },
    { immediate: true },
  )

  /**
   * 必须钉在最前的列：`fixed: 'left'`。
   *
   * 判定只看 `fixed`，不要求页面同时声明 `lockVisible`：固定方向是 el-table 的
   * **布局约束**（固定列必须连续贴在对应侧），而 `lockVisible` 只是「用户不该关掉它」。
   * 页面漏写锁定声明时，用户把别的列拖到它前面，固定层就会盖住内容。
   */
  function isPinnedHead(col: ArtTableColumn | undefined): boolean {
    return col?.fixed === 'left'
  }

  /**
   * 必须钉在最后的列：`fixed: 'right'` 与锁定列（如操作列）。
   *
   * 同理，`fixed: 'right'` 的列即使没声明 `lockVisible` 也不能被拖离最后一列 ——
   * 一旦它后面还有列（用户把别的列拖到「操作」那一行、或直接拖动操作列），
   * 右固定的 sticky 层会盖住后面的列：表现就是「列顺序乱了」，而且顺序已经被写进
   * localStorage，刷新也回不来，只能去列设置点重置。
   */
  function isPinnedTail(col: ArtTableColumn | undefined): boolean {
    return Boolean(col && (col.lockVisible || col.fixed === 'right'))
  }

  /** 顺序固定、不可拖动 / 不可作为落点的列（首尾两个方向，弹窗里的拖拽规则共用） */
  function isPinnedColumn(col: ArtTableColumn | undefined): boolean {
    return isPinnedHead(col) || isPinnedTail(col)
  }

  /**
   * 锁定列按 `fixed` 方向归位：`fixed: 'left'` 钉在最前，`fixed: 'right'` / 锁定列固定在末尾。
   *
   * el-table 要求固定列必须连续地贴在对应侧，否则固定层会错位；
   * 而固定列用户拖不动（拖拽规则见 onColumnDragStart / onColumnDragOver），
   * 所以归位只能在这里兜：本地旧顺序里它不在首/尾时，也要回到该在的位置
   * （历史记录里已经写歪的顺序，靠这里一次性纠正回来）。
   * 例：业务页账户层的「状态」列就是 `fixed: 'left'` + `lockVisible`，
   * 它必须永远是第一列（横向滚动时钉在最左）。
   */
  function orderLocked(list: string[]): string[] {
    const head: string[] = []
    const normal: string[] = []
    const tail: string[] = []
    for (const prop of list) {
      const col = columnMap.value.get(prop)
      if (isPinnedHead(col)) {
        head.push(prop)
      } else if (isPinnedTail(col)) {
        tail.push(prop)
      } else {
        normal.push(prop)
      }
    }

    return [...head, ...normal, ...tail]
  }

  /**
   * 按用户拖拽的顺序重排，**没记录过的列留在它声明的位置**。
   *
   * 【为什么不按「未记录的列一律追加到末尾」排】列顺序是按 `storageId` 存的，而
   * `/demo/consume` 这类页面一个存储标识下挂了多套列（账户 / 项目 / 单元三层）：
   * 在 A 层点过「确定」后，B 层会拿 A 层的完整顺序去套，B 层独有的名称列（不在 A 层
   * 顺序里）就整列被甩到最后 —— 表现就是「列顺序自己乱了」，而且刷新也回不来
   * （记录在 localStorage 里），只能去列设置点重置。页面新增一列时同理。
   *
   * 【规则】以当前列的**声明顺序**为骨架：已记录的列按记录顺序落位，未记录的列
   * 挂到「它前面最近的已记录列」之后（前面没有已记录列就排最前）。这样跨层共用的
   * 记录只会影响它自己那几列，别的列仍在原位；新增列也会出现在代码里声明的位置。
   */
  const orderedColumns = computed(() => {
    const declared = columns.value.map((col) => col.prop)
    const existing = new Set(declared)
    // 记录里可能残留已删除的列、也可能重复：先按当前列过滤并去重
    const stored = [...new Set(columnOrder.value.filter((prop) => existing.has(prop)))]

    const materialize = (list: string[]): ArtTableColumn[] =>
      orderLocked(list)
        .map((prop) => columnMap.value.get(prop))
        .filter((col): col is ArtTableColumn => col !== undefined)

    if (!stored.length) {
      return materialize(declared)
    }

    const known = new Set(stored)
    /** 未记录的列：key 是它前面最近的已记录列（`''` = 前面没有已记录列） */
    const pending = new Map<string, string[]>()
    let anchor = ''
    for (const prop of declared) {
      if (known.has(prop)) {
        anchor = prop
        continue
      }
      const list = pending.get(anchor) ?? []
      list.push(prop)
      pending.set(anchor, list)
    }

    const merged = [...(pending.get('') ?? [])]
    for (const prop of stored) {
      merged.push(prop)
      merged.push(...(pending.get(prop) ?? []))
    }

    return materialize(merged)
  })

  /** 可见列（锁定列永远可见） */
  const visibleColumns = computed(() =>
    orderedColumns.value.filter((c) => c.lockVisible || !hiddenColumns.value.includes(c.prop)),
  )

  /* ---- 列设置弹窗（草稿态：确定才生效，取消即丢弃） ---- */
  const columnDialogVisible = ref(false)
  /** 草稿顺序：弹窗里拖拽后的 prop 列表 */
  const draftOrder = ref<string[]>([])
  const draftHidden = ref<string[]>([])
  const draftSummaryHidden = ref<string[]>([])
  /** 草稿里被关掉列头排序的列 */
  const draftSortDisabled = ref<string[]>([])
  /** 草稿里开启隐私遮罩的列 */
  const draftPrivacy = ref<string[]>([])
  /** 草稿里点过「重置列宽」：点确定时才真正恢复默认列宽 */
  const draftResetWidths = ref(false)

  /** 弹窗列表：按草稿顺序映射回列定义 */
  const dialogColumns = computed(() =>
    draftOrder.value.map((prop) => columnMap.value.get(prop)).filter((col): col is ArtTableColumn => col !== undefined),
  )

  /** 汇总展示已勾选数量（表头显示「汇总展示（6/24）」） */
  const summaryDraftCount = computed(
    () => dialogColumns.value.filter((col) => !draftSummaryHidden.value.includes(col.prop)).length,
  )

  /** 打开弹窗：把当前生效值拷进草稿 */
  function openColumnDialog(): void {
    draftOrder.value = orderedColumns.value.map((col) => col.prop)
    draftHidden.value = [...hiddenColumns.value]
    draftSummaryHidden.value = [...summaryHiddenColumns.value]
    draftSortDisabled.value = [...sortDisabledColumns.value]
    draftPrivacy.value = [...privacyColumns.value]
    draftResetWidths.value = false
    columnDialogVisible.value = true
  }

  /** 草稿里只保留「仍存在的列」，避免页面改列后残留僵尸项 */
  function sanitizeDraftList(list: string[]): string[] {
    return list.filter((prop) => columnMap.value.has(prop))
  }

  function toggleDraftVisible(prop: string, visible: boolean): void {
    const next = new Set(draftHidden.value)
    if (visible) {
      next.delete(prop)
    } else {
      next.add(prop)
    }
    draftHidden.value = [...next]
  }

  function toggleDraftSummary(prop: string, selected: boolean): void {
    const next = new Set(draftSummaryHidden.value)
    if (selected) {
      next.delete(prop)
    } else {
      next.add(prop)
    }
    draftSummaryHidden.value = [...next]
  }

  /** 开关某列的列头排序（仅对页面声明了 `sortable: 'custom'` 的列生效） */
  function toggleDraftSort(prop: string, enabled: boolean): void {
    const next = new Set(draftSortDisabled.value)
    if (enabled) {
      next.delete(prop)
    } else {
      next.add(prop)
    }
    draftSortDisabled.value = [...next]
  }

  /** 开关某列的隐私遮罩：开启后单元格先显示小眼睛，鼠标悬停才显示内容 */
  function toggleDraftPrivacy(prop: string, enabled: boolean): void {
    const next = new Set(draftPrivacy.value)
    if (enabled) {
      next.add(prop)
    } else {
      next.delete(prop)
    }
    draftPrivacy.value = [...next]
  }

  /** 行尾「清空」：取消该列的汇总展示 */
  function clearDraftSummary(prop: string): void {
    toggleDraftSummary(prop, false)
  }

  function clearAllDraftSummary(): void {
    draftSummaryHidden.value = dialogColumns.value.map((col) => col.prop)
  }

  /** 重置列宽：只清掉拖拽过的列宽（确定后生效，与其它草稿改动保持一致） */
  function resetDraftWidths(): void {
    draftResetWidths.value = true
  }

  /**
   * 重置列：回到**代码里声明的默认值**，而不是「全部显示」——
   * 声明顺序 + 页面 `default-hidden` 声明的隐藏列 + 汇总全部展示
   * + 页面声明了服务端排序的列全部开启 + 页面声明 `defaultPrivacy` 的列开启遮罩，**不动列宽**。
   *
   * 举例：日志页把 `trace_id` 声明为默认隐藏，重置后它必须重新收起来；
   * 若按「全部显示」处理，点重置反而把页面特意隐藏的列打开了。
   */
  function resetColumnDraft(): void {
    draftOrder.value = columns.value.map((col) => col.prop)
    // 只保留仍存在、且不是锁定列的默认隐藏项（组件 defaultHidden + 列 defaultShow: false）
    draftHidden.value = sanitizeDraftList([...defaultHiddenColumns.value]).filter(
      (prop) => !columnMap.value.get(prop)?.lockVisible,
    )
    draftSummaryHidden.value = []
    draftSortDisabled.value = []
    // 回到列声明 `defaultPrivacy` 的默认隐私（锁定列已在 defaultPrivacyColumns 里排除）
    draftPrivacy.value = sanitizeDraftList([...defaultPrivacyColumns.value])
  }

  /** 全部重置：列设置（含列声明的默认隐私）+ 列宽一起回默认 */
  function resetAllDraft(): void {
    resetColumnDraft()
    draftResetWidths.value = true
  }

  function applyColumnSetting(): void {
    columnOrder.value = orderLocked(sanitizeDraftList(draftOrder.value))
    persistOrder()

    // 锁定列（如操作列）永远可见：即使草稿里被关掉也不写回
    hiddenColumns.value = sanitizeDraftList(draftHidden.value).filter((prop) => !columnMap.value.get(prop)?.lockVisible)
    persistHidden()

    summaryHiddenColumns.value = sanitizeDraftList(draftSummaryHidden.value)
    persistSummary()

    // 只保留「页面确实声明了服务端排序能力」的列，避免页面改列后留下僵尸开关
    sortDisabledColumns.value = sanitizeDraftList(draftSortDisabled.value).filter(
      (prop) => columnMap.value.get(prop)?.sortable === 'custom',
    )
    persistSortable()

    // 只保留仍存在、且不是锁定列（操作列）的隐私开关
    privacyColumns.value = sanitizeDraftList(draftPrivacy.value).filter(
      (prop) => !columnMap.value.get(prop)?.lockVisible,
    )
    persistPrivacy()

    /*
     * 当前排序列被关掉 / 被隐藏时清掉排序：
     * 箭头已经不在表头上了，数据却还按它排，用户会以为「排序坏了」。
     * writeSort 会顺带回到第 1 页重新请求。
     */
    const currentSort = sort()?.sort.value
    const currentCol = currentSort ? columnMap.value.get(currentSort.prop) : undefined
    if (currentSort && (!currentCol || hiddenColumns.value.includes(currentSort.prop) || !isSortEnabled(currentCol))) {
      sort()?.writeSort('', '')
    }

    if (draftResetWidths.value) {
      resetWidths()
    }
    draftResetWidths.value = false
    columnDialogVisible.value = false
  }

  /* ---- 弹窗内拖拽排序（原生 HTML5 DnD，不额外引依赖） ---- */
  const draggingProp = ref('')
  const dragOverProp = ref('')

  function onColumnDragStart(col: ArtTableColumn, event: DragEvent): void {
    // 首尾固定的列（操作列 / 左侧固定的开关列）不给拖：它由 `orderLocked` 归位，拖动只会白折腾
    if (isPinnedColumn(col)) {
      event.preventDefault()

      return
    }
    draggingProp.value = col.prop
    dragOverProp.value = ''
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = 'move'
      // Firefox 必须写一次数据，否则拖拽不会启动
      event.dataTransfer.setData('text/plain', col.prop)
    }
  }

  function onColumnDragOver(col: ArtTableColumn, event: DragEvent): void {
    /*
     * 固定列（操作列 / 左侧固定的开关列）不接受落点。
     *
     * 「落在操作列上」会被换成「插到操作列之后」——而它是 `fixed: 'right'`，
     * 落在它后面就等于把列塞进了固定层底下（刷新也回不来）。固定列由 `orderLocked`
     * 钉在首尾，插进去本来也没意义，这里直接拒绝，连落点高亮都不画。
     */
    if (!draggingProp.value || draggingProp.value === col.prop || isPinnedColumn(col)) {
      return
    }
    event.preventDefault()
    if (event.dataTransfer) {
      event.dataTransfer.dropEffect = 'move'
    }
    dragOverProp.value = col.prop
  }

  function onColumnDragLeave(col: ArtTableColumn, event: DragEvent): void {
    // dragleave 会从行内子元素上冒泡：指针还在本行里时不要清掉插入线，否则会闪
    const row = event.currentTarget as HTMLElement | null
    const next = event.relatedTarget as Node | null
    if (row && next && row.contains(next)) {
      return
    }
    if (dragOverProp.value === col.prop) {
      dragOverProp.value = ''
    }
  }

  /** 把 `from` 插到 `to` 的位置（拖放与触摸拖拽共用同一套换位规则） */
  function moveColumn(from: string, to: string): void {
    if (!from || !to || from === to) {
      return
    }
    const list = [...draftOrder.value]
    const fromIndex = list.indexOf(from)
    const toIndex = list.indexOf(to)
    if (fromIndex < 0 || toIndex < 0) {
      return
    }
    list.splice(fromIndex, 1)
    list.splice(toIndex, 0, from)
    draftOrder.value = orderLocked(list)
  }

  function onColumnDrop(target: ArtTableColumn, event: DragEvent): void {
    event.preventDefault()
    const from = draggingProp.value
    onColumnDragEnd()
    moveColumn(from, target.prop)
  }

  function onColumnDragEnd(): void {
    draggingProp.value = ''
    dragOverProp.value = ''
  }

  /* ---- 触摸拖拽（手机端）：触屏没有 HTML5 拖放，由弹窗的手势事件驱动同一套草稿排序 ---- */
  function onColumnTouchStart(prop: string): void {
    const col = columnMap.value.get(prop)
    if (!col || isPinnedColumn(col)) {
      return
    }
    draggingProp.value = prop
    dragOverProp.value = ''
  }

  /** 手指经过某行：只记落点（画插入高亮），不立即换位，松手时才提交 */
  function onColumnTouchOver(prop: string): void {
    const col = columnMap.value.get(prop)
    // 与原生拖放的规则一致：固定列不接受落点
    if (!draggingProp.value || draggingProp.value === prop || !col || isPinnedColumn(col)) {
      return
    }
    dragOverProp.value = prop
  }

  /** 松手提交 / 手势被打断放弃：`commit=false` 时只清状态，顺序不变 */
  function onColumnTouchEnd(commit: boolean): void {
    const from = draggingProp.value
    const to = commit ? dragOverProp.value : ''
    onColumnDragEnd()
    moveColumn(from, to)
  }

  return {
    // 列设置生效值
    hiddenColumns,
    columnOrder,
    summaryHiddenColumns,
    sortDisabledColumns,
    privacyColumns,
    effectiveDefaultSort,
    columnMap,
    orderedColumns,
    visibleColumns,
    orderLocked,
    // 查询辅助
    isPrivacyEnabled,
    isServerSortable,
    isSortEnabled,
    // 弹窗草稿
    columnDialogVisible,
    draftOrder,
    draftHidden,
    draftSummaryHidden,
    draftSortDisabled,
    draftPrivacy,
    draftResetWidths,
    dialogColumns,
    summaryDraftCount,
    openColumnDialog,
    toggleDraftVisible,
    toggleDraftSummary,
    toggleDraftSort,
    toggleDraftPrivacy,
    clearDraftSummary,
    clearAllDraftSummary,
    resetDraftWidths,
    resetColumnDraft,
    resetAllDraft,
    applyColumnSetting,
    // 拖拽
    draggingProp,
    dragOverProp,
    onColumnDragStart,
    onColumnDragOver,
    onColumnDragLeave,
    onColumnDrop,
    onColumnDragEnd,
    // 触摸拖拽（手机端）
    onColumnTouchStart,
    onColumnTouchOver,
    onColumnTouchEnd,
  }
}
