<!--
  搜索区（从 `ArtTable` 拆出的纯展示层）。

  搜索项按列的 `filter` 配置自动生成，和列头筛选共用同一份 query，
  两边天然联动（列头改了，这里的值跟着变；这里查询了，列头图标也会高亮）。
  条件多时折叠，只显示前几项，点「展开」看全部。

  **草稿仍由 `useArtTable` 持有**，这里通过 `drafts` 传入并按字段读写：
  草稿对象是 `reactive` 的共享模型（不是本组件的局部状态），所以用
  `:model-value` + `@update:model-value` 显式写回，而不是把 prop 当 v-model 直接赋属性 ——
  后者在模板里等于原地改 prop，既难读也会被 lint 判成 prop 变更。
-->
<template>
  <el-card v-if="columns.length || hasExtra" class="art-table-search" shadow="never">
    <!-- 查询 / 重置按钮与 #search-extra 里的页面控件都跟随按钮尺寸偏好 -->
    <el-config-provider :size="buttonSize">
      <!--
        页面自定义搜索项（如层级切换）通过 #search-extra 注入，排在自动生成的搜索项前面；
        没有 filter 列配置的页面也能用这张搜索卡承载自己的搜索 UI。
      -->
      <slot name="search-extra" />
      <el-form v-if="columns.length" class="art-table-search-form" :inline="true" @submit.prevent>
        <el-form-item v-for="col in visibleColumns" :key="col.prop" :label="col.label" class="art-table-search-item">
          <!-- 枚举：多选下拉（与列头弹层同一套取值，多值按逗号拼接） -->
          <el-select
            v-if="isMulti(col)"
            :model-value="enumOf(col.prop)"
            multiple
            collapse-tags
            collapse-tags-tooltip
            clearable
            :placeholder="t('core.table.filterAll')"
            @update:model-value="emit('update-enum', col.prop, $event)"
          >
            <el-option v-for="opt in options(col)" :key="opt.value" :label="opt.label" :value="opt.value" />
          </el-select>
          <!-- 日期：范围选择（带时分秒，起止分别写入 startKey / endKey） -->
          <el-date-picker
            v-else-if="col.filter?.type === 'date'"
            :model-value="dateOf(col.prop)"
            v-bind="datePickerProps"
            @update:model-value="emit('update-date', col.prop, $event)"
          />
          <!-- 长文本（JSON 片段）：多行输入，Ctrl+Enter 提交，避免换行即搜索 -->
          <el-input
            v-else-if="col.filter?.type === 'textarea'"
            :model-value="textOf(col.prop)"
            type="textarea"
            :rows="col.filter?.rows ?? 3"
            class="art-table-search-textarea"
            :placeholder="col.filter?.placeholder || t('core.table.filterTextPlaceholder')"
            @update:model-value="emit('update-text', col.prop, $event)"
            @keydown.ctrl.enter="emit('search')"
          />
          <!-- 数值：排序值 / 额度 / 阈值这类（后端要求数字类型，别用 text 传字符串） -->
          <el-input
            v-else-if="col.filter?.type === 'number'"
            :model-value="textOf(col.prop)"
            clearable
            inputmode="decimal"
            :placeholder="col.filter?.placeholder || t('core.table.filterNumberPlaceholder')"
            @update:model-value="emit('update-text', col.prop, $event)"
            @keyup.enter="emit('search')"
          />
          <!-- 单个日期：与 `date` 的区别是不带时分秒、只有一个字段 -->
          <el-date-picker
            v-else-if="col.filter?.type === 'day'"
            :model-value="textOf(col.prop)"
            type="date"
            value-format="YYYY-MM-DD"
            clearable
            :placeholder="col.filter?.placeholder || t('core.table.filterDatePlaceholder')"
            @update:model-value="emit('update-text', col.prop, $event)"
          />
          <!-- 三态开关：全部 / 是 / 否（清空即全部） -->
          <el-select
            v-else-if="col.filter?.type === 'switch'"
            :model-value="textOf(col.prop)"
            clearable
            :placeholder="t('core.table.filterAll')"
            @update:model-value="emit('update-text', col.prop, $event)"
          >
            <el-option :label="t('core.table.filterYes')" value="1" />
            <el-option :label="t('core.table.filterNo')" value="0" />
          </el-select>
          <!-- 文本：模糊查询 -->
          <el-input
            v-else
            :model-value="textOf(col.prop)"
            clearable
            :placeholder="col.filter?.placeholder || t('core.table.filterTextPlaceholder')"
            @update:model-value="emit('update-text', col.prop, $event)"
            @keyup.enter="emit('search')"
          />
        </el-form-item>
      </el-form>
      <div v-if="columns.length" class="art-table-search-actions">
        <el-button type="primary" @click="emit('search')">
          <template #icon><i class="ri-search-line" /></template>
          {{ t('core.common.search') }}
        </el-button>
        <el-button @click="emit('reset')">
          <template #icon><i class="ri-restart-line" /></template>
          {{ t('core.table.reset') }}
        </el-button>
        <!-- 搜索条件超过折叠阈值时才给展开入口 -->
        <el-button v-if="columns.length > limit" link type="primary" @click="emit('toggle-expand')">
          {{ expanded ? t('core.table.searchCollapse') : t('core.table.searchExpand') }}
          <el-icon class="art-table-search-arrow">
            <i v-if="expanded" class="ri-arrow-up-s-line" />
            <i v-else class="ri-arrow-down-s-line" />
          </el-icon>
        </el-button>
      </div>
    </el-config-provider>
  </el-card>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { TableSize } from '@/composables/useTableSize'
import { isMultiFilter, optionsOf, type FilterDrafts } from '@/utils/artTable'
import type { ArtTableColumn, ArtTableFilterOption } from '@/types/table'

const props = defineProps<{
  /** 参与搜索的列（声明了 filter 的全部列） */
  columns: ArtTableColumn[]
  /** 折叠状态下实际渲染的列（已生效的条件优先，见 useArtTable） */
  visibleColumns: ArtTableColumn[]
  /** 搜索草稿（由 useArtTable 持有的 reactive 对象） */
  drafts: FilterDrafts
  /** 字典列候选项（后端字典） */
  dictOptions: Record<string, ArtTableFilterOption[]>
  /** 日期范围选择器公共配置（与列头弹层共用） */
  datePickerProps: Record<string, unknown>
  /** 控件尺寸（密度偏好） */
  buttonSize: TableSize
  /** 是否处于展开态（决定「展开 / 收起」文案与箭头方向） */
  expanded: boolean
  /** 折叠阈值（超过才显示展开入口） */
  limit: number
  /**
   * 页面是否提供了 `#search-extra`。
   *
   * 不能在这里判 `$slots['search-extra']`：外壳为了透传，**总是**会传一个转发插槽进来，
   * 于是「有没有页面自定义搜索项」在子组件里永远为真 —— 没有 filter 列的表格也会多出一张空卡。
   */
  hasExtra: boolean
}>()

const emit = defineEmits<{
  search: []
  reset: []
  'toggle-expand': []
  /** 草稿写回：单向数据流（草稿归 useArtTable 所有，这里只上报改动） */
  'update-text': [prop: string, value: string]
  'update-enum': [prop: string, value: (string | number)[]]
  'update-date': [prop: string, value: [string, string] | null]
}>()

const { t } = useI18n({ useScope: 'global' })

/** 多选类筛选（enum / dict） */
function isMulti(col: ArtTableColumn): boolean {
  return isMultiFilter(col)
}

/** 候选项（字典列读后端，其余读列声明） */
function options(col: ArtTableColumn): ArtTableFilterOption[] {
  return optionsOf(col, props.dictOptions)
}

function textOf(prop: string): string {
  return props.drafts.text[prop] ?? ''
}

function enumOf(prop: string): (string | number)[] {
  return props.drafts.enum[prop] ?? []
}

function dateOf(prop: string): [string, string] | null {
  return props.drafts.date[prop] ?? null
}
</script>
