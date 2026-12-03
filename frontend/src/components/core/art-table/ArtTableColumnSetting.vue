<!--
  列设置（从 `ArtTable` 拆出的接线层）。

  DOM 与样式已经在 `ArtColumnSettingDialog`（纯展示、无状态）里；这里只做
  「`useColumnSettings` 的草稿值 → 弹窗 props」与「弹窗事件 → 草稿操作」的接线，
  让 `ArtTable.vue` 的外壳不必再摊开 30 行 props/events。

  状态仍然只由 `useColumnSettings` 持有：本组件不复制任何值，
  否则「确定才生效、取消即丢弃」的草稿语义会在两处各写一遍。
-->
<template>
  <ArtColumnSettingDialog
    :model-value="settings.columnDialogVisible.value"
    :columns="settings.dialogColumns.value"
    :hidden="settings.draftHidden.value"
    :sort-disabled="settings.draftSortDisabled.value"
    :privacy="settings.draftPrivacy.value"
    :summary-hidden="settings.draftSummaryHidden.value"
    :summary-enabled="summaryEnabled"
    :summary-count="settings.summaryDraftCount.value"
    :dragging-prop="settings.draggingProp.value"
    :drag-over-prop="settings.dragOverProp.value"
    :reset-widths-pending="settings.draftResetWidths.value"
    @update:model-value="onVisibleChange"
    @toggle-visible="settings.toggleDraftVisible"
    @toggle-sort="settings.toggleDraftSort"
    @toggle-privacy="settings.toggleDraftPrivacy"
    @toggle-summary="settings.toggleDraftSummary"
    @clear-summary="settings.clearDraftSummary"
    @clear-all-summary="settings.clearAllDraftSummary"
    @reset-widths="settings.resetDraftWidths"
    @reset-columns="settings.resetColumnDraft"
    @reset-all="settings.resetAllDraft"
    @confirm="settings.applyColumnSetting"
    @drag-start="settings.onColumnDragStart"
    @drag-over="settings.onColumnDragOver"
    @drag-leave="settings.onColumnDragLeave"
    @drop="settings.onColumnDrop"
    @drag-end="settings.onColumnDragEnd"
    @touch-drag-start="settings.onColumnTouchStart"
    @touch-drag-over="settings.onColumnTouchOver"
    @touch-drag-end="settings.onColumnTouchEnd"
  />
</template>

<script setup lang="ts">
import ArtColumnSettingDialog from '../ArtColumnSettingDialog.vue'
import { useColumnSettings } from '@/composables/useColumnSettings'

type ColumnSettingsApi = ReturnType<typeof useColumnSettings>

defineProps<{
  /** `useColumnSettings` 的完整返回值（草稿 + 拖拽 + 持久化都在里面） */
  settings: ColumnSettingsApi
  /** 页面是否提供了汇总来源（决定「汇总展示」列是否可勾选） */
  summaryEnabled: boolean
}>()

/**
 * 只上报「弹窗该开还是该关」，写回 `columnDialogVisible` 由父组件做 ——
 * 本组件不持有状态，也不直接改传入对象的 ref（那是 prop 变异）。
 */
const emit = defineEmits<{
  'update:model-value': [value: boolean]
}>()

function onVisibleChange(value: boolean): void {
  emit('update:model-value', value)
}
</script>
