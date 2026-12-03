<template>
  <el-popover
    v-model:visible="visible"
    :width="width"
    :disabled="disabled"
    trigger="click"
    placement="bottom-start"
    popper-class="art-table-select-popper"
  >
    <template #reference>
      <el-input
        :model-value="summaryText"
        :placeholder="placeholder || t('core.common.tableSelect.placeholder')"
        :disabled="disabled"
        :clearable="clearable && hasValue"
        readonly
        class="art-table-select-trigger"
        @clear="onClear"
      >
        <template #suffix>
          <el-icon class="art-table-select-arrow"><ArtIcon name="icon-arrow-down" /></el-icon>
        </template>
      </el-input>
    </template>

    <div class="art-table-select">
      <div v-if="searchable" class="art-table-select-search">
        <el-input
          v-model="keyword"
          size="small"
          clearable
          :placeholder="searchPlaceholder || t('core.common.search')"
          @keyup.enter="load(1)"
          @clear="load(1)"
        />
      </div>

      <el-table
        ref="tableRef"
        v-loading="loading"
        :data="list"
        :row-key="rowKey"
        size="small"
        height="300"
        highlight-current-row
        @row-click="onRowClick"
        @selection-change="onSelectionChange"
      >
        <el-table-column v-if="multiple" type="selection" width="42" reserve-selection />
        <el-table-column
          v-for="col in columns"
          :key="col.prop"
          :prop="col.prop"
          :label="col.label"
          :width="col.width"
          :min-width="col.minWidth ?? 100"
          :align="col.align ?? 'left'"
          show-overflow-tooltip
        />
        <template #empty>
          <el-empty :description="t('core.common.tableSelect.empty')" :image-size="60" />
        </template>
      </el-table>

      <div class="art-table-select-footer">
        <span v-if="multiple" class="art-table-select-count">
          {{ t('core.common.tableSelect.selected', { count: pending.length }) }}
        </span>
        <el-pagination
          size="small"
          background
          layout="prev, pager, next"
          :current-page="page"
          :page-size="pageSize"
          :total="total"
          @current-change="load"
        />
        <div class="art-table-select-actions">
          <el-button size="small" @click="visible = false">{{ t('core.common.cancel') }}</el-button>
          <el-button size="small" type="primary" @click="confirm">{{ t('core.common.confirm') }}</el-button>
        </div>
      </div>
    </div>
  </el-popover>
</template>

<script lang="ts">
/** 列定义：只保留「表格里看得懂」的几项，筛选/排序/列设置都不在这里做 */
export interface TableSelectColumn {
  prop: string
  label: string
  width?: string | number
  minWidth?: string | number
  align?: 'left' | 'center' | 'right'
}

export type TableSelectValue = string | number
</script>

<script setup lang="ts">
/**
 * 下拉表格选择器（选用户 / 选业务对象 / 选资源 …）。
 *
 * 为什么不用 `el-select`：候选对象有 5~8 个字段时，选项里那一行塞不下，
 * 用户是靠「账号 ID + 名称 + 状态」一起认的。所以直接把表格塞进弹层。
 *
 * 几个必须处理对的点（都是在真实业务里踩过的）：
 *  1. **跨页保持选中**：`row-key` + `:reserve-selection="true"`，翻页回来勾还在；
 *  2. **回显只有 id 没有名字**：列表接口通常不认「按 id 批量查名字」，所以留了
 *     `resolveLabels`，组件只在「有值但没标签」时补一次查询，不会每次值变化都请求；
 *  3. **单选取值即关闭**：单选场景再点一次「确定」纯属多余动作；
 *  4. **成功才更新 v-model**：点「取消」应当丢弃改动，而不是把弹层里的勾选悄悄带出去。
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PageResult } from '@/types/table'
import ArtIcon from './ArtIcon.vue'

const props = withDefaults(
  defineProps<{
    modelValue?: TableSelectValue | TableSelectValue[] | null
    /** 是否多选（多选时值是数组） */
    multiple?: boolean
    /** 列表接口：收到 `{ ...initialQuery, [queryKey], page, limit }` */
    api: (params: Record<string, unknown>) => Promise<PageResult<unknown>>
    columns: TableSelectColumn[]
    /** 固定的附加查询条件（如「只看启用」「限定某个组织」） */
    initialQuery?: Record<string, unknown>
    /** 关键字字段名，默认 `keyword` */
    queryKey?: string
    searchable?: boolean
    searchPlaceholder?: string
    /** 行的唯一键字段，默认 `id` */
    rowKey?: string
    /** 用于显示的名称字段，默认 `name` */
    labelKey?: string
    /** 弹层宽度（px） */
    width?: number
    pageSize?: number
    placeholder?: string
    disabled?: boolean
    clearable?: boolean
    /**
     * 按 id 批量取显示名：只用于**回显**（编辑页拿到旧值、父组件直接塞了 id）。
     *
     * 不传就退回显示 id 本身 —— 虽然难看，但至少不会静默留空。
     */
    resolveLabels?: (ids: TableSelectValue[]) => Promise<Array<{ value: TableSelectValue; label: string }>>
  }>(),
  {
    modelValue: undefined,
    multiple: false,
    initialQuery: () => ({}),
    queryKey: 'keyword',
    searchable: true,
    searchPlaceholder: '',
    rowKey: 'id',
    labelKey: 'name',
    width: 560,
    pageSize: 10,
    placeholder: '',
    disabled: false,
    clearable: true,
    resolveLabels: undefined,
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: TableSelectValue | TableSelectValue[] | null]
  /** 用户点了「确定」（单选取值后也会触发），适合在这里把整行数据带回给页面 */
  change: [rows: Record<string, any>[]]
}>()

const { t } = useI18n({ useScope: 'global' })

const visible = ref(false)
const loading = ref(false)
const list = ref<Record<string, any>[]>([])
const total = ref(0)
const page = ref(1)
const keyword = ref('')
/** el-table 的实例方法（只声明用到的几个，避免把整个 TableInstance 类型拖进来） */
interface TableRef {
  clearSelection: () => void
  getSelectionRows: () => Record<string, any>[]
  toggleRowSelection: (row: Record<string, any>, selected?: boolean) => void
}

const tableRef = ref<TableRef | null>(null)

/** 弹层里的暂存选择：点「确定」才生效 */
const pending = ref<Record<string, any>[]>([])
/** 已确认的选中行（用来渲染触发器上的文字） */
const selected = ref<Record<string, any>[]>([])

const hasValue = computed(() => {
  const value = props.modelValue
  return Array.isArray(value) ? value.length > 0 : value !== null && value !== undefined && value !== ''
})

const summaryText = computed(() => {
  if (selected.value.length === 0) {
    return hasValue.value && !Array.isArray(props.modelValue) ? String(props.modelValue) : ''
  }
  if (!props.multiple) {
    return String(selected.value[0]?.[props.labelKey] ?? selected.value[0]?.[props.rowKey] ?? '')
  }
  return selected.value.map((row) => String(row[props.labelKey] ?? row[props.rowKey])).join('、')
})

function valueOf(row: Record<string, any>): TableSelectValue {
  return row[props.rowKey]
}

async function load(targetPage = 1): Promise<void> {
  loading.value = true
  try {
    const params: Record<string, unknown> = { ...props.initialQuery, page: targetPage, limit: props.pageSize }
    const word = keyword.value.trim()
    if (word) {
      params[props.queryKey] = word
    }
    const res = await props.api(params)
    list.value = (res?.list ?? []) as Record<string, any>[]
    total.value = res?.total ?? 0
    page.value = targetPage
  } catch {
    // 失败提示由请求拦截器统一给；这里保留旧数据，用户可以直接重试
  } finally {
    loading.value = false
  }
}

function syncTableSelection(): void {
  if (!props.multiple) {
    return
  }
  // 表头勾选态需要跟着 pending 走，否则翻页回来视觉上像是「清空了」
  const keys = new Set(pending.value.map(valueOf))
  list.value.forEach((row) => {
    tableRef.value?.toggleRowSelection?.(row, keys.has(valueOf(row)))
  })
}

/**
 * 勾选变化要**合并**而不是覆盖。
 *
 * `reserve-selection` 只在「行还在表里」时保留勾选：翻到第 2 页时，第 1 页勾的行
 * 不在 `list` 里，`rows` 自然也不含它们。直接 `pending = rows` 会让「翻页后确认」
 * 丢掉前面几页的选择 —— 这是这类选择器最典型的线上事故。
 */
function onSelectionChange(rows: Record<string, any>[]): void {
  const currentKeys = new Set(list.value.map(valueOf))
  const offPage = pending.value.filter((row) => !currentKeys.has(valueOf(row)))
  pending.value = [...offPage, ...rows]
}

function onRowClick(row: Record<string, any>): void {
  if (props.multiple) {
    // 多选时点整行等同于勾选：只有勾选列可点的话，目标太小
    tableRef.value?.toggleRowSelection?.(row)
    return
  }
  pending.value = [row]
  confirm()
}

function confirm(): void {
  if (props.multiple) {
    selected.value = [...pending.value]
    emit('update:modelValue', selected.value.map(valueOf))
  } else {
    const row = pending.value[0]
    selected.value = row ? [row] : []
    emit('update:modelValue', row ? valueOf(row) : null)
  }
  emit('change', selected.value)
  visible.value = false
}

function onClear(): void {
  selected.value = []
  pending.value = []
  emit('update:modelValue', props.multiple ? [] : null)
  emit('change', [])
}

/**
 * 回显：只处理「有值但还没有标签」的情况。
 *
 * `selected` 已经有内容说明是用户刚选的（行数据齐全），不必再问一次接口；
 * 这个判断也顺带挡住了 `confirm()` 之后 modelValue 变化引起的重复请求。
 */
async function resolveSelected(): Promise<void> {
  const value = props.modelValue
  const ids: TableSelectValue[] = Array.isArray(value)
    ? value
    : value === null || value === undefined || value === ''
      ? []
      : [value]
  if (ids.length === 0) {
    selected.value = []
    return
  }
  if (selected.value.length === ids.length && selected.value.every((row) => ids.includes(valueOf(row)))) {
    return
  }
  if (!props.resolveLabels) {
    // 没有解析器：把 id 当成标签显示，至少让用户看到「已经选了东西」
    selected.value = ids.map((id) => ({ [props.rowKey]: id, [props.labelKey]: String(id) }) as Record<string, any>)
    return
  }
  try {
    const rows = await props.resolveLabels(ids)
    selected.value = rows.map(
      (item) => ({ [props.rowKey]: item.value, [props.labelKey]: item.label }) as Record<string, any>,
    )
  } catch {
    selected.value = ids.map((id) => ({ [props.rowKey]: id, [props.labelKey]: String(id) }) as Record<string, any>)
  }
}

watch(
  () => props.modelValue,
  () => {
    void resolveSelected()
  },
  { immediate: true, deep: true },
)

watch(visible, (value) => {
  if (value) {
    // 每次打开都从第一页、空关键字开始：上次的搜索词留在框里会让人以为「列表只有这些」
    keyword.value = ''
    pending.value = [...selected.value]
    void load(1)
    return
  }
  // 关闭时清掉 el-table 的勾选态（避免「取消后重开还带着上次的勾」），
  // 但 `pending` 要留成已确认的那份，否则跨页已选的行下次打开会丢。
  tableRef.value?.clearSelection()
  pending.value = [...selected.value]
})

// 列表换了（翻页 / 搜索 / 首次打开）之后，把 pending 里的勾选还原到表格上
watch(list, () => {
  if (visible.value) {
    void Promise.resolve().then(syncTableSelection)
  }
})
</script>

<style scoped>
.art-table-select-trigger :deep(.el-input__inner) {
  cursor: pointer;
}

.art-table-select-arrow {
  font-size: 12px;
  color: var(--art-muted);
}

.art-table-select-search {
  margin-bottom: 8px;
}

.art-table-select-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  margin-top: 8px;
}

.art-table-select-count {
  font-size: 12px;
  color: var(--art-sub);
}

.art-table-select-actions {
  display: flex;
  gap: 8px;
  margin-left: auto;
}
</style>
