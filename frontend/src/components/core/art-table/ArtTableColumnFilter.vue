<!--
  列头筛选（从 `ArtTable` 拆出的纯展示层）。

  渲染「标题 + 漏斗图标 + 弹层」：枚举 / 字典列弹层里是复选下拉，文本列是模糊查询输入框，
  日期列是范围选择器。真正的过滤都在后端做 —— 弹层只负责收集草稿，
  点「筛选」时 emit 给 `useArtTable` 写回 query。

  草稿（`drafts`）由 `useArtTable` 持有，这里按字段读写（同 `ArtTableSearch` 的理由：
  不把 prop 当 v-model 原地赋属性）。
-->
<template>
  <span class="art-table-head-label" :style="{ textAlign: headAlignOf(column) }">{{ column.label }}</span>
  <!--
    日期范围的日历面板是双月并排 + 时间列，弹层要放宽才放得下，
    其余类型（枚举 / 文本）保持窄面板。
  -->
  <el-popover
    :width="column.filter?.type === 'date' ? 760 : 230"
    trigger="click"
    placement="bottom-start"
    @show="emit('open')"
  >
    <template #reference>
      <el-icon
        class="art-table-head-filter"
        :class="{ 'is-active': active }"
        :title="t('core.table.columnFilter')"
        @click.stop
      >
        <i class="ri-filter-3-line" />
      </el-icon>
    </template>
    <template #default="{ hide }">
      <div class="art-table-head-panel">
        <!--
          枚举：复选下拉框。这里必须 teleported=false ——
          下拉面板默认挂到 body，会被 el-popover 的「点击外部即关闭」判成外部点击，
          勾第一个选项弹层就没了；留在弹层内部才能连续多选。
        -->
        <el-select
          v-if="isMulti"
          :model-value="enumOf"
          size="small"
          multiple
          collapse-tags
          collapse-tags-tooltip
          clearable
          :teleported="false"
          :placeholder="t('core.table.filterAll')"
          @update:model-value="emit('update-enum', column.prop, $event)"
        >
          <el-option v-for="opt in options" :key="opt.value" :label="opt.label" :value="opt.value" />
        </el-select>
        <!-- 日期：范围选择（起止写 start/end 两个字段） -->
        <div v-else-if="column.filter?.type === 'date'" class="art-table-date-picker">
          <!--
            同样必须 teleported=false：日历面板默认挂到 body，
            点面板会被 el-popover 判成「点击外部」而直接关掉弹层。
          -->
          <el-date-picker
            :model-value="dateOf"
            v-bind="datePickerProps"
            :teleported="false"
            @update:model-value="emit('update-date', column.prop, $event)"
          />
        </div>
        <!-- 长文本（JSON 片段）：多行输入，Ctrl+Enter 应用筛选 -->
        <el-input
          v-else-if="column.filter?.type === 'textarea'"
          :model-value="textOf"
          type="textarea"
          size="small"
          :rows="column.filter?.rows ?? 3"
          :placeholder="column.filter?.placeholder || t('core.table.filterTextPlaceholder')"
          @update:model-value="emit('update-text', column.prop, $event)"
          @keydown.ctrl.enter="confirm(hide)"
        />
        <!-- 文本：模糊查询输入框 -->
        <el-input
          v-else
          :model-value="textOf"
          size="small"
          clearable
          :placeholder="column.filter?.placeholder || t('core.table.filterTextPlaceholder')"
          @update:model-value="emit('update-text', column.prop, $event)"
          @keyup.enter="confirm(hide)"
        />
        <!-- 规范：重置在左、筛选在右，均为按钮形式（筛选为主题色 primary） -->
        <div class="art-table-head-actions">
          <el-button size="small" @click="clear(hide)">{{ t('core.table.reset') }}</el-button>
          <el-button size="small" type="primary" @click="confirm(hide)">{{ t('core.table.filterConfirm') }}</el-button>
        </div>
      </div>
    </template>
  </el-popover>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { headAlignOf, isMultiFilter, optionsOf, type FilterDrafts } from '@/utils/artTable'
import type { ArtTableColumn, ArtTableFilterOption } from '@/types/table'

const props = defineProps<{
  /** 当前列 */
  column: ArtTableColumn
  /** 该列是否已有生效的筛选（漏斗图标高亮） */
  active: boolean
  /** 列头筛选草稿（由 useArtTable 持有的 reactive 对象） */
  drafts: FilterDrafts
  /** 字典列候选项（后端字典） */
  dictOptions: Record<string, ArtTableFilterOption[]>
  /** 日期范围选择器公共配置 */
  datePickerProps: Record<string, unknown>
}>()

const emit = defineEmits<{
  /** 打开弹层：让父组件把草稿对齐到当前条件，避免显示上一次的输入 */
  open: []
  /** 应用本列筛选 */
  apply: []
  /** 重置本列筛选 */
  reset: []
  /** 草稿写回：单向数据流（草稿归 useArtTable 所有，这里只上报改动） */
  'update-text': [prop: string, value: string]
  'update-enum': [prop: string, value: (string | number)[]]
  'update-date': [prop: string, value: [string, string] | null]
}>()

const { t } = useI18n({ useScope: 'global' })

/** 多选类筛选（enum / dict） */
const isMulti = computed(() => isMultiFilter(props.column))

/** 候选项（字典列读后端，其余读列声明） */
const options = computed<ArtTableFilterOption[]>(() => optionsOf(props.column, props.dictOptions))

const textOf = computed(() => props.drafts.text[props.column.prop] ?? '')
const enumOf = computed(() => props.drafts.enum[props.column.prop] ?? [])
const dateOf = computed(() => props.drafts.date[props.column.prop] ?? null)

/** 应用筛选并收起弹层 */
function confirm(hide: () => void): void {
  emit('apply')
  hide()
}

/** 重置筛选并收起弹层 */
function clear(hide: () => void): void {
  emit('reset')
  hide()
}
</script>
