<!--
  单元格渲染（从 `ArtTable` 拆出）。

  职责：按列的 `editable` 声明在「编辑态控件 / 非编辑态可点区域」之间分发，
  并把非编辑态的内容交给页面的 `#display` 插槽（页面用 `slot` 自绘时传，未传则显示文本）。

  为什么编辑态控件也放在这里：它是「同一格子的两种形态」，拆到两个组件反而要把
  `editingValue` 的写入路径分叉两次；集中在这里，提交逻辑只有 `emit('commit')` 一条路。

  编辑状态本身（哪个格子在编辑、草稿值）仍由 `useArtTable` 持有：
  `editing` / `editingValue` 进来，`start` / `commit` / `cancel` / `update:editingValue` 回去。
-->
<template>
  <template v-if="column.editable && editing">
    <el-switch
      v-if="column.editable.type === 'switch'"
      :model-value="switchValue"
      @update:model-value="onUpdate"
      @change="emit('commit')"
    />
    <el-select
      v-else-if="column.editable.type === 'select'"
      :model-value="editingValue"
      size="small"
      class="art-cell-control"
      v-bind="column.editable.props"
      @update:model-value="onUpdate"
      @change="emit('commit')"
    >
      <el-option
        v-for="option in column.editable.options ?? []"
        :key="String(option.value)"
        :label="option.label"
        :value="option.value"
      />
    </el-select>
    <el-input-number
      v-else-if="column.editable.type === 'number'"
      :model-value="numberValue"
      size="small"
      controls-position="right"
      class="art-cell-control"
      v-bind="column.editable.props"
      @update:model-value="onUpdate"
      @keyup.enter="emit('commit')"
      @blur="emit('commit')"
    />
    <el-date-picker
      v-else-if="column.editable.type === 'date'"
      :model-value="editingValue"
      type="date"
      size="small"
      value-format="YYYY-MM-DD"
      class="art-cell-control"
      v-bind="column.editable.props"
      @update:model-value="onUpdate"
      @change="emit('commit')"
    />
    <el-input
      v-else
      :model-value="textValue"
      :type="column.editable.type === 'textarea' ? 'textarea' : 'text'"
      :autosize="column.editable.type === 'textarea' ? { minRows: 1, maxRows: 3 } : undefined"
      size="small"
      class="art-cell-control"
      v-bind="column.editable.props"
      @update:model-value="onUpdate"
      @keyup.enter="emit('commit')"
      @keydown.esc="emit('cancel')"
      @blur="emit('commit')"
    />
  </template>
  <!--
    非编辑态：可点区域。负边距抵消 el-table 单元格的内边距（见样式），
    点击进入编辑态；只读列只渲染内容、不响应点击。
  -->
  <div
    v-else-if="column.editable"
    class="art-cell-edit"
    :class="{ 'is-readonly': readonly }"
    :title="readonly ? '' : t('core.table.clickToEdit')"
    @click="emit('start')"
  >
    <slot name="display" :row="row" :index="index" :value="cellValue">
      <span>{{ text }}</span>
    </slot>
  </div>
  <!-- 不可编辑的列：只有页面声明了 slot 才会走到这里（否则 el-table 自己渲染文本） -->
  <slot v-else name="display" :row="row" :index="index" :value="cellValue" />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { cellTextOf } from '@/utils/artTable'
import type { ArtTableColumn } from '@/types/table'

const props = defineProps<{
  /** 列定义（渲染分发依据 `column.editable`） */
  column: ArtTableColumn
  /**
   * 当前行。
   *
   * 刻意用 `any` 而不是 `Record<string, any>`：这个值会通过 `#display` 插槽回到页面，
   * 而页面的处理函数普遍按自己的行类型声明（如 `FansSummaryRow`）。写成 Record 会让
   * 30+ 页面的插槽回调突然需要加断言 —— 契约与拆分前（el-table 给的 `any`）保持一致。
   */
  row: any
  /** 行号（页内序号，formatter 用） */
  index: number
  /** 该格是否处于编辑态 */
  editing: boolean
  /** 该格是否只读（全局锁定或列声明的行级只读） */
  readonly: boolean
  /** 编辑草稿值（由 useArtTable 持有） */
  editingValue: any
}>()

const emit = defineEmits<{
  'update:editingValue': [value: unknown]
  start: []
  commit: []
  cancel: []
}>()

const { t } = useI18n({ useScope: 'global' })

/** 单元格原值（页面 `slot` 常需要它直接参与渲染） */
const cellValue = computed(() => (props.row as Record<string, unknown>)[props.column.prop])

/** 非编辑态文本：有 formatter 走 formatter */
const text = computed(() => cellTextOf(props.column, props.row, props.index))

/*
 * 三个按类型收窄的 v-model 代理。
 *
 * 控件对值类型有要求（`el-switch` 要 boolean、`el-input-number` 要 number），
 * 而草稿是 `unknown`：直接绑过不了类型检查，在模板里写 `as` 又会把模板编译依赖到
 * TS 表达式支持上。用 computed 的 setter 把值写回同一个 prop，提交路径仍只有一条。
 */
const switchValue = computed<boolean>(() => Boolean(props.editingValue))

const numberValue = computed<number | undefined>(() =>
  typeof props.editingValue === 'number' ? props.editingValue : undefined,
)

const textValue = computed<string>(() =>
  props.editingValue === null || props.editingValue === undefined ? '' : String(props.editingValue),
)

/** 控件改动统一回写草稿（提交由各控件的 change / blur / enter 触发） */
function onUpdate(value: unknown): void {
  emit('update:editingValue', value)
}
</script>
