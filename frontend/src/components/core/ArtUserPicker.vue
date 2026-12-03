<template>
  <ArtFormDialog v-model="visible" :title="title || t('core.common.userPicker.title')" @submit="confirm">
    <!-- 已选的人以标签展示：只靠下方列表的勾选态，用户看不出「一共选了谁」 -->
    <div v-if="chips.length" class="art-user-picker-chips">
      <el-tag v-for="chip in chips" :key="chip.id" closable size="small" @close="removeChip(chip.id)">
        {{ chip.name }}
      </el-tag>
      <el-button link type="primary" size="small" @click="clearAll">
        {{ t('core.common.nodePicker.clear') }}
      </el-button>
    </div>

    <ArtNodePicker
      v-model="draft"
      :search="search"
      :multiple="multiple"
      :node-key="valueKey"
      :label-field="labelKey"
      :selected-row="selectedRow"
      :placeholder="searchPlaceholder"
      :label-fn="labelFn"
    />
  </ArtFormDialog>
</template>

<script lang="ts">
export interface ArtUserPickerName {
  id: number
  name: string
}
</script>

<script setup lang="ts">
/**
 * 人员选择弹窗（多选人为主的场景：公告接收人、任务负责人、通知对象）。
 *
 * 它只是 `ArtNodePicker` 的一层弹窗包装，额外解决了「选完了怎么看选的是谁」：
 *  - 已选的人以标签形式列在弹窗顶部，可单个移除；
 *  - `v-model` 只有 id，标签文字来自 `resolveNames`（**只在打开时查一次**，
 *    没有它就退回显示 id —— 至少不会静默空白）；
 *  - 点「确定」才写回，取消即丢弃（弹窗里的勾选不影响外层表单）。
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ArtFormDialog from './ArtFormDialog.vue'
import ArtNodePicker from './ArtNodePicker.vue'

type NodeRow = Record<string, any>

const { t } = useI18n({ useScope: 'global' })

const props = withDefaults(
  defineProps<{
    /** 受控显隐（`v-model:open`） */
    open: boolean
    /** 选中的人员 id（多选为数组） */
    modelValue?: number | number[] | null
    /** 远程搜索实现，交给 ArtNodePicker */
    search?: (keyword: string) => Promise<NodeRow[]>
    /** 按 id 批量取姓名（用于回显标签） */
    resolveNames?: (ids: number[]) => Promise<ArtUserPickerName[]>
    multiple?: boolean
    title?: string
    searchPlaceholder?: string
    /** id 字段名，默认 `id` */
    valueKey?: string
    /** 名字字段名，默认 `name` */
    labelKey?: string
    /** 自定义展示文本（如「张三（开发部）」） */
    labelFn?: (row: NodeRow) => string
  }>(),
  {
    modelValue: null,
    open: false,
    search: undefined,
    resolveNames: undefined,
    multiple: true,
    title: '',
    searchPlaceholder: '',
    valueKey: 'id',
    labelKey: 'name',
    labelFn: undefined,
  },
)

const emit = defineEmits<{
  'update:open': [value: boolean]
  'update:modelValue': [value: number | number[] | null]
  /** 确认后回传选中的人员（含姓名），页面可直接渲染 */
  change: [people: ArtUserPickerName[]]
}>()

const visible = computed({
  get: () => props.open,
  set: (value: boolean) => {
    emit('update:open', value)
  },
})

/** 弹窗内的暂存值 */
const draft = ref<number | number[] | null>(null)
/** id → 姓名（回显用） */
const names = ref<Record<number, string>>({})
/** 远程模式下 ArtNodePicker 需要知道当前选中项长什么样才能显示 */
const selectedRow = ref<NodeRow | null>(null)

const ids = computed<number[]>(() => {
  const value = props.modelValue
  if (value === null || value === undefined) {
    return []
  }
  return (Array.isArray(value) ? value : [value]).map(Number).filter((id) => Number.isInteger(id) && id > 0)
})

const chips = computed<ArtUserPickerName[]>(() => ids.value.map((id) => ({ id, name: names.value[id] ?? String(id) })))

async function loadNames(list: number[]): Promise<void> {
  if (list.length === 0 || !props.resolveNames) {
    return
  }
  try {
    const rows = await props.resolveNames(list)
    const next = { ...names.value }
    rows.forEach((row) => {
      next[row.id] = row.name
    })
    names.value = next
  } catch {
    // 查不到名字就显示 id，不打断选择流程
  }
}

/** 打开时同步暂存值 + 补一次姓名；关闭时什么都不做（取消即丢弃） */
watch(
  () => props.open,
  (open) => {
    if (!open) {
      return
    }
    draft.value = Array.isArray(props.modelValue) ? [...props.modelValue] : props.modelValue
    void loadNames(ids.value)
  },
)

function removeChip(id: number): void {
  if (props.multiple) {
    draft.value = ids.value.filter((item) => item !== id)
    return
  }
  draft.value = null
}

function clearAll(): void {
  draft.value = props.multiple ? [] : null
}

function confirm(): void {
  const value = draft.value
  const nextIds = (Array.isArray(value) ? value : value === null ? [] : [value]).map(Number)

  emit('update:modelValue', props.multiple ? nextIds : (nextIds[0] ?? null))
  void loadNames(nextIds).then(() => {
    emit(
      'change',
      nextIds.map((id) => ({ id, name: names.value[id] ?? String(id) })),
    )
  })
  visible.value = false
}

/** 给 ArtNodePicker 的远程模式提供回显行（它只在搜索结果里渲染，见其 `selectedRow` 说明） */
watch(
  () => [props.open, props.modelValue] as const,
  () => {
    const first = ids.value[0]
    selectedRow.value = first
      ? ({ [props.valueKey]: first, [props.labelKey]: names.value[first] ?? '' } as NodeRow)
      : null
  },
  { immediate: true },
)
</script>

<style scoped>
.art-user-picker-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
  margin-bottom: 10px;
}
</style>
