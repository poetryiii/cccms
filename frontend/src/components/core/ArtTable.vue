<!--
  全站列表页的表格基座。
  
  **本文件只做外壳**：结构（搜索卡 → 主卡 → 分页 / 右键菜单 / 列设置弹窗）与对外契约
  （props / emits / slots / expose）留在这里，具体实现分在三处：

    - `composables/useArtTable.ts`      状态与逻辑（筛选草稿、列设置、量宽、行内编辑…）
    - `components/core/art-table/*`     五个子组件（搜索 / 工具栏 / 列头筛选 / 单元格 / 列设置）
    - `components/core/art-table/art-table.css`  全部样式

  为什么样式单独成文件：拆出的子组件各自渲染一部分 DOM，Vue 的 scoped 样式只会给
  「本组件模板里的元素」加作用域 id，子组件内部元素匹配不到 `ArtTable` 的 scoped 规则。
  与其把样式拆成五份再靠 `:deep()` 互相穿透，不如集中成一份以 `.art-table` 为根的全局样式
  （所有选择器都带 `art-table-` / `art-` 前缀，不会外溢到别的组件）。

  ⚠️ 对外契约一个字都不能动：30+ 页面直接 `<ArtTable>` 调用，props / 事件 / 插槽 / ref 方法
  的增删都等于改那些页面。
-->
<template>
  <div class="art-table" :class="{ 'is-narrow': isMobile }">
    <!-- 搜索区：与表格卡片同级，单独一张卡放在表格上方（生成逻辑见 useArtTable） -->
    <ArtTableSearch
      :columns="searchColumns"
      :visible-columns="visibleSearchColumns"
      :drafts="searchDrafts"
      :dict-options="dictOptions"
      :date-picker-props="datePickerProps"
      :button-size="effectiveButtonSize"
      :expanded="searchExpanded"
      :limit="SEARCH_COLLAPSE_LIMIT"
      :has-extra="Boolean($slots['search-extra'])"
      @search="submitSearch"
      @reset="resetSearch"
      @toggle-expand="toggleSearchExpanded"
      @update-text="setSearchDraftText"
      @update-enum="setSearchDraftEnum"
      @update-date="setSearchDraftDate"
    >
      <template #search-extra><slot name="search-extra" /></template>
    </ArtTableSearch>

    <!-- 全屏作用在**整张卡片**上（含工具栏），否则全屏后按钮也被盖住，没法退出 -->
    <el-card class="art-table-main" :class="{ 'is-fullscreen': isFullscreen, 'is-borderless': !border }" shadow="never">
      <ArtTableToolbar
        :recycle="recycle"
        :selection="selection"
        :selected-count="selected.length"
        :loading="loading"
        :button-size="effectiveButtonSize"
        :is-fullscreen="isFullscreen"
        :is-mobile="isMobile"
        :density="effectiveSize"
        :restore-auth="recycleAuth.restore"
        :force-delete-auth="recycleAuth.forceDelete"
        :scheme-enabled="schemeEnabled"
        :schemes="filterSchemes"
        :has-saved="filterHasSaved"
        @restore="emit('restore')"
        @force-delete="emit('force-delete')"
        @refresh="emit('refresh')"
        @toggle-fullscreen="toggleFullscreen"
        @density-change="onDensityChange"
        @open-column-setting="openColumnDialog"
        @refresh-schemes="refreshFilterPanel"
        @save-scheme="saveFilterScheme"
        @apply-scheme="applyFilterScheme"
        @remove-scheme="removeFilterScheme"
        @clear-saved="clearFilterSaved"
      >
        <template #toolbar><slot name="toolbar" /></template>
        <template #toolbar-right><slot name="toolbar-right" /></template>
      </ArtTableToolbar>

      <!--
        表格主体同样套一层 provider：单元格内容（操作按钮等）由页面插槽渲染，
        props 管不到它们的尺寸，只有 provider 能把密度档位传下去。
      -->
      <el-config-provider :size="effectiveButtonSize">
        <div class="art-table-wrap" :class="{ 'is-compact': effectiveSize === 'small' }">
          <!-- 勾选汇总：只在开了 selectionSummary 且有勾选时占位，未勾选不影响表格高度 -->
          <div v-if="selectionSummary && selected.length" class="art-table-selected">
            <span>{{ t('core.table.selectedSummary', { count: selected.length }) }}</span>
            <el-button link type="primary" size="small" @click="clearSelection">
              {{ t('core.table.clearSelection') }}
            </el-button>
          </div>
          <el-table
            ref="tableRef"
            v-bind="$attrs"
            :key="columnKey"
            v-loading="loading"
            :data="data"
            :size="effectiveSize"
            :row-key="rowKey"
            :height="tableHeight"
            :default-expand-all="tree && treeExpand === true"
            :tree-props="{ children: 'children' }"
            :default-sort="effectiveDefaultSort"
            :show-summary="showSummary"
            :summary-method="resolvedSummaryMethod"
            :sum-text="summaryText || t('core.table.summary')"
            :stripe="stripe"
            :border="border"
            :cell-class-name="cellClassName"
            highlight-current-row
            @selection-change="onSelectionChange"
            @row-click="onRowClickSelect"
            @sort-change="onSortChange"
            @header-dragend="onHeaderDragend"
            @row-contextmenu="onRowContextmenu"
            @cell-click="onCellClick"
          >
            <!--
              展开行（el-table 的 type="expand"）：内容由页面的 #expand 插槽决定，
              用于「这行有归属信息但不必常驻一列」的场景（如报表页把上级维度收进行内）。
              与 selection 一样属于结构列：不进列设置、不参与列显隐记忆、不参与量宽。
            -->
            <el-table-column v-if="expand" type="expand" width="48">
              <template #default="scope">
                <slot name="expand" :row="scope.row" :index="scope.$index" />
              </template>
            </el-table-column>

            <!--
              刻意不开 reserve-selection：勾选状态跨刷新保留会留下「勾着但已不在当前列表里」的
              脏状态（例如批量移动附件后），批量操作容易误伤看不见的行。
            -->
            <el-table-column v-if="selection" type="selection" width="46" />

            <el-table-column v-for="col in visibleColumns" :key="col.prop" v-bind="columnProps(col)">
              <!--
                列头自定义：页面声明了 headerSlot 时，整个表头交给页面插槽自绘
                （典型用法是把筛选条件放进列头，如业务页的「名称 + 状态」）。
                优先级高于列头筛选 —— 两者都声明时以插槽为准。
              -->
              <template v-if="col.headerSlot || col.filter" #header>
                <slot v-if="col.headerSlot" :name="col.headerSlot" :column="col" :label="col.label" />
                <ArtTableColumnFilter
                  v-else
                  :column="col"
                  :active="isFilterActive(col)"
                  :drafts="filterDrafts"
                  :dict-options="dictOptions"
                  :date-picker-props="datePickerProps"
                  @open="syncFilterDraft(col)"
                  @apply="applyFilter(col)"
                  @reset="resetFilter(col)"
                  @update-text="setFilterDraftText"
                  @update-enum="setFilterDraftEnum"
                  @update-date="setFilterDraftDate"
                />
              </template>

              <!--
                只有「可编辑」或「页面自绘（slot）」的列才接管单元格渲染，
                其余列继续走 el-table 自己的 formatter / 溢出省略，行为与拆分前一致。
              -->
              <template v-if="col.editable || col.slot" #default="scope">
                <ArtTableCell
                  :column="col"
                  :row="scope.row"
                  :index="scope.$index"
                  :editing="isEditingCell(scope.row, col.prop)"
                  :readonly="isEditReadonly(col, scope.row)"
                  :editing-value="editingValue"
                  @update:editing-value="setEditingValue"
                  @start="startEdit(scope.row, col)"
                  @commit="commitEdit"
                  @cancel="cancelEdit"
                >
                  <template v-if="col.slot" #display="cell">
                    <slot :name="col.slot" :row="cell.row" :index="cell.index" :value="cell.value" />
                  </template>
                </ArtTableCell>
              </template>
            </el-table-column>

            <!--
              回收站模式：操作列由表格统一渲染，页面的「操作」列（slot=action）被换掉。
              宽度同样走自适应（「彻底删除」在英文下是 `Delete permanently`，130 根本放不下）。
            -->
            <el-table-column
              v-if="recycle"
              :label="t('core.table.action')"
              :width="fitWidths[RECYCLE_FIT_KEY] ?? RECYCLE_ACTION_WIDTH"
              class-name="art-action-cell art-fit-recycle-action"
              label-class-name="art-action-head art-fit-recycle-action"
              align="center"
              header-align="center"
              fixed="right"
            >
              <template #default="{ row }">
                <el-button v-auth="recycleAuth.restore" link type="primary" @click="emit('restore', row)">
                  {{ t('core.table.restore') }}
                </el-button>
                <el-button v-auth="recycleAuth.forceDelete" link type="danger" @click="emit('force-delete', row)">
                  {{ t('core.table.forceDelete') }}
                </el-button>
              </template>
            </el-table-column>

            <!--
              空态分两种：真没数据 vs 筛选没命中。
              后者如果只说「暂无数据」，用户会以为数据被删了，进而去别处翻——
              这里直接给个「清空筛选」，把最常见的自救助手放在眼前。
            -->
            <template #empty>
              <el-empty
                :description="hasActiveFilter ? t('core.table.emptyFiltered') : t('core.table.empty')"
                :image-size="80"
              >
                <el-button v-if="hasActiveFilter" size="small" @click="clearAllFilters">
                  {{ t('core.table.clearFilter') }}
                </el-button>
              </el-empty>
            </template>
          </el-table>
        </div>
      </el-config-provider>

      <div v-if="pagination" class="art-table-pager">
        <div class="art-table-pager-left">
          <slot name="pager-left" />
        </div>
        <el-pagination
          :size="pagerSize"
          :current-page="page"
          :page-size="limit"
          :total="total"
          :page-sizes="pagerSizes"
          :layout="pagerLayout"
          background
          @current-change="onCurrentChange"
          @size-change="onSizeChange"
        />
      </div>
    </el-card>

    <!--
      行右键菜单：只在页面声明了 #context-menu 插槽时才渲染（见 onRowContextmenu 的判断）。
      挂到 body 是因为 el-table 的容器有 overflow: hidden，菜单贴着表格边缘时会直接被裁掉。
    -->
    <Teleport to="body">
      <div v-if="ctxVisible" ref="ctxMenuRef" class="art-ctx-menu" role="menu" :style="ctxStyle" @contextmenu.prevent>
        <slot name="context-menu" :row="ctxRow" :column="ctxColumn" :index="ctxIndex" :close="closeContextMenu" />
      </div>
    </Teleport>

    <!-- 列设置弹窗：所有改动先落在草稿里，点「确定」才写回并持久化，「取消」直接丢弃 -->
    <ArtTableColumnSetting
      :settings="columnSettings"
      :summary-enabled="summaryEnabled"
      @update:model-value="setColumnDialogVisible"
    />
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ArtTableColumnSetting from './art-table/ArtTableColumnSetting.vue'
import ArtTableColumnFilter from './art-table/ArtTableColumnFilter.vue'
import ArtTableCell from './art-table/ArtTableCell.vue'
import ArtTableSearch from './art-table/ArtTableSearch.vue'
import ArtTableToolbar from './art-table/ArtTableToolbar.vue'
import { useArtTable } from '@/composables/useArtTable'
import { RECYCLE_ACTION_WIDTH, RECYCLE_FIT_KEY } from '@/utils/artTable'
import type { ArtTableEmits, ArtTableInstance, ArtTableProps } from './art-table/types'

// 未声明的属性（row-class-name / span-method / lazy + load …）要落到内部的 el-table 上，
// 而不是被根 div 吃掉：否则页面想做树表懒加载、行高亮规则都无从下手
defineOptions({ inheritAttrs: false })

const props = withDefaults(defineProps<ArtTableProps>(), {
  loading: false,
  total: 0,
  rowKey: 'id',
  height: '100%',
  stripe: true,
  border: true,
  searchLimit: 4,
  selectionSummary: false,
  pageSizes: () => [10, 15, 30, 50, 100],
  selection: false,
  rowClickSelect: false,
  expand: false,
  pagination: true,
  tree: false,
  treeExpand: true,
  storageKey: '',
  recycle: false,
  summaryMethod: undefined,
  summaryData: undefined,
  summaryText: '',
  defaultHidden: () => [],
  editDisabled: false,
})

const emit = defineEmits<ArtTableEmits>()

/** 分页由父页面双向绑定，方便 useTable 直接复用；无分页表格可不传 */
const page = defineModel<number>('page', { default: 1 })
const limit = defineModel<number>('limit', { default: 15 })

const { t } = useI18n({ useScope: 'global' })

/*
 * 两个模板 ref 必须在 SFC 里声明：模板中的 `ref="tableRef"` / `ref="ctxMenuRef"`
 * 只对「本组件声明的 ref」可靠回填（composable 里创建再解构出去的绑定，
 * 编译器只当它是「也许是 ref」，赋值可能落在绑定而不是 `.value` 上）。
 */
const tableRef = ref<ArtTableInstance>()
const ctxMenuRef = ref<HTMLElement | null>(null)

/**
 * 整行点击即勾选（`rowClickSelect`，需同时开 `selection`）。
 *
 * 批量删除 / 批量分配时，让人瞄准行首那个小方框太费劲：点行内任意空白处就切换勾选。
 * 行内的按钮 / 链接 / 输入框 / 勾选框自己处理点击，这里按事件源排除 ——
 * 否则点「编辑」会顺手把行勾上，批量操作很容易误伤。
 */
function onRowClickSelect(row: Record<string, any>, _column: unknown, event: MouseEvent): void {
  if (!props.rowClickSelect || !props.selection) {
    return
  }

  const target = event.target as HTMLElement | null
  // 勾选列自己的 checkbox / label 也会命中这里，交给 el-table 原生逻辑，避免来回切换
  if (
    target !== null &&
    target.closest(
      'button, a, input, textarea, select, label, .el-checkbox, .el-radio, .el-switch, .el-select, .el-input, .el-link',
    ) !== null
  ) {
    return
  }

  tableRef.value?.toggleRowSelection(row)
}

/*
 * 状态与逻辑全部在 composable 里（见文件头部说明）。
 * 这里解构出来只为模板直接可用 —— 解构 ref 仍保持响应式（模板读取会自动 unref）。
 */
const {
  isMobile,
  effectiveSize,
  effectiveButtonSize,
  tableHeight,
  onDensityChange,
  isFullscreen,
  toggleFullscreen,
  clearSelection,
  selected,
  onSelectionChange,
  pagerLayout,
  pagerSize,
  pagerSizes,
  onCurrentChange,
  onSizeChange,
  onSortChange,
  visibleColumns,
  columnKey,
  columnProps,
  effectiveDefaultSort,
  onHeaderDragend,
  fitWidths,
  columnSettings,
  openColumnDialog,
  summaryEnabled,
  showSummary,
  resolvedSummaryMethod,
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
  ctxVisible,
  ctxRow,
  ctxColumn,
  ctxIndex,
  ctxStyle,
  onRowContextmenu,
  closeContextMenu,
  cellClassName,
  onCellClick,
  dictOptions,
  datePickerProps,
  filterDrafts,
  setFilterDraftText,
  setFilterDraftEnum,
  setFilterDraftDate,
  isFilterActive,
  syncFilterDraft,
  applyFilter,
  resetFilter,
  hasActiveFilter,
  clearAllFilters,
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
  schemeEnabled,
  filterSchemes,
  filterHasSaved,
  refreshFilterPanel,
  saveFilterScheme,
  applyFilterScheme,
  removeFilterScheme,
  clearFilterSaved,
  recycleAuth,
} = useArtTable({ props, emit, page, limit, tableRef, ctxMenuRef })

/** 列设置弹窗的开关：状态在 `useColumnSettings` 里，这里只负责写回 */
function setColumnDialogVisible(value: boolean): void {
  columnSettings.columnDialogVisible.value = value
}

/**
 * 暴露给页面的命令式能力。
 *
 * 页面拿 `ref` 直接调，避免为了「批量操作成功后清空勾选」「树表展开后重排列宽」
 * 这类动作往组件里塞一堆 props + watch。保持克制：只暴露 el-table 已有的方法，
 * 不新增业务语义（业务状态由页面自己维护）。
 */
defineExpose({
  /** el-table 实例（需要更底层的操作时用） */
  tableRef,
  clearSelection,
  toggleRowSelection: (row: Record<string, any>, selected?: boolean) =>
    tableRef.value?.toggleRowSelection(row, selected),
  toggleAllSelection: () => tableRef.value?.toggleAllSelection(),
  /** 列宽错位（树表展开 / 容器尺寸变化后）用它重排 */
  doLayout: () => tableRef.value?.doLayout(),
  /** 全屏状态（页面需要在全屏时隐藏某些控件时可用） */
  isFullscreen,
  toggleFullscreen,
  /** 行内编辑：有改动的行（配合「批量保存」按钮用） */
  getChangedRows,
  /** 行内编辑：某行是否改过（页面可据此给行加底色） */
  isRowChanged,
  /** 行内编辑：保存成功后清空改动记录 */
  resetChanges,
  /** 行内编辑：回滚某一格（校验失败时） */
  revertCellChange,
  /** 行内编辑：手动进入 / 退出编辑态 */
  startEdit,
  commitEdit,
  cancelEdit,
})
</script>

<style src="./art-table/art-table.css"></style>
