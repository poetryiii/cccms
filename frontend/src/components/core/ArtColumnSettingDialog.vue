<!--
  列设置弹窗（从 `ArtTable` 拆出的纯展示层）。

  **不含任何状态**：草稿态、持久化、与 `useTable` 排序的联动都在 `useColumnSettings` 里，
  本组件只负责把传入的草稿值画出来，用户操作一律以事件抛回。这样拆的理由只有一个 ——
  `ArtTable.vue` 已经是全站最大的单文件，改列设置不该在两千行里翻找。

  从 `ArtTable` 迁出时**逐字保留**了原有的 DOM 结构与样式（含 `:global(.art-column-dialog)`），
  所以视觉与交互零变化；改样式请两边一起想清楚是不是真的只影响列设置。
-->
<template>
  <el-dialog
    :model-value="modelValue"
    :title="t('core.table.columnSetting')"
    append-to-body
    class="art-column-dialog"
    @update:model-value="(value: boolean) => emit('update:modelValue', value)"
  >
    <div class="art-column-panel">
      <!--
        表头并入滚动容器内部（`position: sticky` 吸顶），而不是放在外面：
        窄屏下列宽放不下时靠**横向滚动**解决，表头必须跟着一起滚
        （放在外面就只有数据行会滚，勾选框与表头标题会错位）。
      -->
      <div class="art-column-list">
        <div class="art-column-row art-column-row--head">
          <span class="art-column-drag" />
          <span class="art-column-name">{{ t('core.table.columnName') }}</span>
          <!-- 四个开关项打包成一组，与数据行共用同一套网格列宽，逐列对齐 -->
          <div class="art-column-cells">
            <span class="art-column-cell">{{ t('core.table.columnVisible') }}</span>
            <span class="art-column-cell">{{ t('core.table.columnSort') }}</span>
            <span class="art-column-cell">{{ t('core.table.columnPrivacy') }}</span>
            <span class="art-column-cell">
              {{ t('core.table.columnSummary') }}（{{ summaryCount }}/{{ columns.length }}）
            </span>
          </div>
          <button
            type="button"
            class="art-column-clear-all"
            :disabled="summaryCount === 0"
            :title="t('core.table.clearAllSummary')"
            @click="emit('clear-all-summary')"
          >
            {{ t('core.table.columnClear') }}
          </button>
        </div>
        <div
          v-for="col in columns"
          :key="col.prop"
          class="art-column-row"
          :data-prop="col.prop"
          :class="{
            'is-dragging': draggingProp === col.prop,
            'is-drop-target': dragOverProp === col.prop,
            'is-locked': isDragLocked(col),
          }"
          :draggable="!isDragLocked(col)"
          @dragstart="emit('drag-start', col, $event)"
          @dragover="emit('drag-over', col, $event)"
          @dragleave="emit('drag-leave', col, $event)"
          @drop="emit('drop', col, $event)"
          @dragend="emit('drag-end')"
        >
          <!--
            拖拽手柄同时是触摸拖拽的落点：触屏没有 HTML5 拖放（dragstart 不会触发），
            所以这里再挂一套 pointer 事件，按住手柄上下滑动即可换位。
            手势挂手柄而不是整行，是为了让「在行上上下滑 = 滚动列表」的直觉不被破坏。
            DOM 上带 data-prop，手势过程中用 elementFromPoint 判断手指落在哪一行。
          -->
          <i
            class="art-column-drag"
            :class="isDragLocked(col) ? 'ri-lock-2-line' : 'ri-draggable'"
            :title="isDragLocked(col) ? t('core.table.columnLocked') : t('core.table.columnDragHint')"
            @pointerdown="onHandlePointerDown(col, $event)"
            @pointermove="onHandlePointerMove"
            @pointerup="onHandlePointerUp"
            @pointercancel="onHandlePointerCancel"
          />
          <span class="art-column-name" :title="col.label">{{ col.label }}</span>
          <div class="art-column-cells">
            <span class="art-column-cell">
              <el-checkbox
                :model-value="!hidden.includes(col.prop)"
                :disabled="col.lockVisible"
                @change="(checked: string | number | boolean) => emit('toggle-visible', col.prop, Boolean(checked))"
              />
            </span>
            <span class="art-column-cell">
              <el-checkbox
                :model-value="col.sortable === 'custom' && !sortDisabled.includes(col.prop)"
                :disabled="col.sortable !== 'custom'"
                :title="col.sortable === 'custom' ? '' : t('core.table.sortUnavailable')"
                @change="(checked: string | number | boolean) => emit('toggle-sort', col.prop, Boolean(checked))"
              />
            </span>
            <span class="art-column-cell">
              <el-checkbox
                :model-value="privacy.includes(col.prop)"
                :disabled="col.lockVisible"
                :title="col.lockVisible ? t('core.table.privacyLocked') : t('core.table.privacyHint')"
                @change="(checked: string | number | boolean) => emit('toggle-privacy', col.prop, Boolean(checked))"
              />
            </span>
            <span class="art-column-cell">
              <el-checkbox
                :model-value="summaryEnabled && !summaryHidden.includes(col.prop)"
                :disabled="!summaryEnabled"
                :title="summaryEnabled ? '' : t('core.table.summaryUnavailable')"
                @change="(checked: string | number | boolean) => emit('toggle-summary', col.prop, Boolean(checked))"
              />
            </span>
          </div>
          <button
            type="button"
            class="art-column-clear"
            :disabled="!summaryEnabled || summaryHidden.includes(col.prop)"
            :title="t('core.table.clearSummary')"
            @click="emit('clear-summary', col.prop)"
          >
            <el-icon><i class="ri-close-line" /></el-icon>
          </button>
        </div>
      </div>
    </div>
    <template #footer>
      <div class="art-column-footer">
        <div class="art-column-footer-resets">
          <el-button link type="primary" @click="emit('reset-widths')">{{ t('core.table.resetWidth') }}</el-button>
          <el-button link type="primary" @click="emit('reset-columns')">{{ t('core.table.resetColumns') }}</el-button>
          <el-button link type="primary" @click="emit('reset-all')">{{ t('core.table.resetAll') }}</el-button>
          <!-- 列宽在弹窗里看不到，用一行小字说明这次重置会在「确定」后生效 -->
          <span v-if="resetWidthsPending" class="art-column-reset-hint">{{ t('core.table.resetWidthPending') }}</span>
        </div>
        <div class="art-column-footer-actions">
          <el-button @click="emit('update:modelValue', false)">{{ t('core.common.cancel') }}</el-button>
          <el-button type="primary" @click="emit('confirm')">{{ t('core.common.confirm') }}</el-button>
        </div>
      </div>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { ArtTableColumn } from '@/types/table'

defineOptions({ name: 'ArtColumnSettingDialog' })

defineProps<{
  /** 弹窗显隐（`v-model`） */
  modelValue: boolean
  /** 草稿顺序下要展示的列 */
  columns: ArtTableColumn[]
  /** 草稿里被隐藏的列 prop */
  hidden: string[]
  /** 草稿里被关掉列头排序的列 prop */
  sortDisabled: string[]
  /** 草稿里开启隐私遮罩的列 prop */
  privacy: string[]
  /** 草稿里不参与汇总的列 prop */
  summaryHidden: string[]
  /** 本表是否开启汇总行（未开启时汇总列整列禁用） */
  summaryEnabled: boolean
  /** 汇总展示已勾选数量（表头显示「汇总展示（6/24）」） */
  summaryCount: number
  /** 正在拖拽的列 prop */
  draggingProp: string
  /** 拖拽经过的列 prop（画落点高亮） */
  dragOverProp: string
  /** 草稿里点过「重置列宽」，确定后才生效 */
  resetWidthsPending: boolean
}>()

/** 事件全部是「用户意图」，不含副作用：真正的写回由 `useColumnSettings` 处理 */
const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  'toggle-visible': [prop: string, visible: boolean]
  'toggle-sort': [prop: string, enabled: boolean]
  'toggle-privacy': [prop: string, enabled: boolean]
  'toggle-summary': [prop: string, selected: boolean]
  'clear-summary': [prop: string]
  'clear-all-summary': []
  'reset-widths': []
  'reset-columns': []
  'reset-all': []
  confirm: []
  'drag-start': [col: ArtTableColumn, event: DragEvent]
  'drag-over': [col: ArtTableColumn, event: DragEvent]
  'drag-leave': [col: ArtTableColumn, event: DragEvent]
  drop: [col: ArtTableColumn, event: DragEvent]
  'drag-end': []
  /*
   * 触摸拖拽（手机端）：HTML5 拖放在触屏上不触发，这里用 pointer 事件把同一个
   * 「开始 → 经过某行 → 结束」的过程报出去，语义与上面那组拖放事件一一对应。
   * `commit = false` 表示手势被系统打断（pointercancel），只清状态不换位。
   */
  'touch-drag-start': [prop: string]
  'touch-drag-over': [prop: string]
  'touch-drag-end': [commit: boolean]
}>()

const { t } = useI18n()

/* ---- 触摸拖拽（触屏没有 HTML5 拖放，用 pointer 事件补齐） ---- */
/** 正在拖拽的 pointerId（0 = 没在拖），用来忽略多点触控里的第二根手指 */
let dragPointerId = 0
/** 上一次上报的落点 prop：手指在同一行里移动时不必反复 emit */
let reportedProp = ''

/** 手指（笔尖）当前压在哪一列上：行上带着 data-prop，命中不到就返回空串 */
function rowPropAt(x: number, y: number): string {
  if (typeof document.elementFromPoint !== 'function') {
    return ''
  }
  const row = document.elementFromPoint(x, y)?.closest('.art-column-row') as HTMLElement | null
  return row?.dataset.prop ?? ''
}

/**
 * 该列是否禁止拖动 / 禁止作为落点。
 *
 * 与 `useColumnSettings` 的 `isPinnedColumn` 同一套判定：`lockVisible`（操作列等不让关掉的列）
 * 与 `fixed: 'left' | 'right'`（固定层必须贴在首/尾）都算。这里只是为了让弹窗别显示一个
 * 拖不动的拖拽手柄 —— 真正的顺序归位在 `orderLocked` 里做。
 *
 * 显隐开关仍只看 `lockVisible`：固定列可以拖动归位，但页面没声明锁定时仍允许用户隐藏它。
 */
function isDragLocked(col: ArtTableColumn): boolean {
  return Boolean(col.lockVisible || col.fixed === 'left' || col.fixed === 'right')
}

function onHandlePointerDown(col: ArtTableColumn, event: PointerEvent): void {
  // 鼠标继续走原生 HTML5 拖放（桌面端行为不变）；固定列不可拖
  if (isDragLocked(col) || event.pointerType === 'mouse') {
    return
  }
  dragPointerId = event.pointerId
  reportedProp = ''
  // 捕获指针：手指滑出行外（甚至滑出弹窗）时仍能收到 move / up，手势不会「卡住」
  try {
    ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
  } catch {
    // 指针在按下的瞬间已失效（极少见）：不捕获也能靠行内冒泡收到 up，不阻断手势
  }
  emit('touch-drag-start', col.prop)
}

function onHandlePointerMove(event: PointerEvent): void {
  if (!dragPointerId || event.pointerId !== dragPointerId) {
    return
  }
  const prop = rowPropAt(event.clientX, event.clientY)
  if (!prop || prop === reportedProp) {
    return
  }
  reportedProp = prop
  emit('touch-drag-over', prop)
}

function onHandlePointerUp(event: PointerEvent): void {
  if (!dragPointerId || event.pointerId !== dragPointerId) {
    return
  }
  finishTouchDrag(event.currentTarget as HTMLElement, true)
}

/** 手势被系统接管（来电、系统手势等）：放弃这次换位，只把状态清干净 */
function onHandlePointerCancel(event: PointerEvent): void {
  if (!dragPointerId || event.pointerId !== dragPointerId) {
    return
  }
  finishTouchDrag(event.currentTarget as HTMLElement, false)
}

function finishTouchDrag(handle: HTMLElement, commit: boolean): void {
  const pointerId = dragPointerId
  dragPointerId = 0
  reportedProp = ''
  try {
    handle.releasePointerCapture?.(pointerId)
  } catch {
    // 指针已经跟着手势结束释放掉了，重复释放会抛，忽略即可
  }
  emit('touch-drag-end', commit)
}
</script>

<style scoped>
/* ---- 列设置弹窗（拖拽手柄 / 列名 / 展示列 / 汇总展示 / 清空） ---- */
.art-column-panel {
  display: flex;
  flex-direction: column;
  min-height: 0;
}

/*
 * 表头与数据行共用同一套网格列宽，保证每一列严格对齐。
 *
 * 四个开关（显示 / 排序 / 隐私 / 汇总）打包成 `.art-column-cells` 这一整块，
 * 而不是各自当一列 —— 只有整块是一个网格项，窄屏下才能整体调整宽度 / 位置，
 * 而不会出现「列名被压成 0 宽、标题与勾选框各说各话」。
 */
.art-column-row {
  display: grid;
  grid-template-columns: 24px minmax(0, 1fr) 344px 44px;
  gap: 8px;
  align-items: center;
  padding: 6px 8px;
  border-radius: 6px;
}

.art-column-cells {
  display: grid;
  grid-template-columns: 64px 64px 64px 128px;
  gap: 8px;
  align-items: center;
  min-width: 0;
}

/*
 * 表头吸顶：表头现在是滚动容器的**第一个子项**，纵向滚动时靠 sticky 钉在顶部
 * （视觉上与放在外面时一致），横向滚动时则跟着数据行一起走 —— 这是窄屏不错位的前提。
 *
 * 因为吸顶元素必须自己盖住从下面滚过去的行，这里要给不透明底色；
 * 原来用 `margin-bottom` 留的空隙不参与绘制，行会从缝里露出，改成 `padding-bottom`。
 */
.art-column-row--head {
  position: sticky;
  top: 0;
  z-index: 2;
  padding-bottom: 10px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
  background: var(--el-dialog-bg-color, var(--el-bg-color));
  border-bottom: 1px solid var(--art-card-border);
  border-radius: 0;
}

/*
 * 双向滚动容器：纵向是原来的列表滚动（吸顶表头不受影响），
 * 横向用于「列宽放不下」的场景 —— 已经不再把列名 / 勾选框压缩到变形，
 * 窄屏下宁可让内容横向滚动。`overflow-y` 一旦不是 visible，
 * `overflow-x` 会被计算成 auto，所以这里不用再单独声明横向。
 * `overscroll-behavior` 防止滚到头之后继续带动弹窗背后的页面。
 */
.art-column-list {
  display: flex;
  flex-direction: column;
  gap: 2px;
  max-height: 52vh;
  padding-right: 2px;
  overflow: auto;
  overscroll-behavior: contain;
}

/* 列清单默认隔行变色（固定开启，不提供开关）：一屏五列勾选框，靠底色便于横向对齐阅读 */
.art-column-list .art-column-row:nth-child(even) {
  background-color: var(--art-column-stripe-bg);
}

.art-column-row:not(.art-column-row--head):hover {
  background: var(--el-fill-color-light);
}

/* 拖拽中的行半透明；落点行整行高亮（不画上下边线：向上/向下拖的插入位置本就不同） */
.art-column-row.is-dragging {
  opacity: 0.4;
}

.art-column-row.is-drop-target {
  background: var(--el-color-primary-light-9);
  box-shadow: inset 0 0 0 1px var(--el-color-primary-light-5);
}

.art-column-drag {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 14px;
  color: var(--art-muted);
  cursor: grab;
  /*
   * 触摸拖拽的前提：手柄上禁止浏览器默认手势。
   * 没有 `touch-action: none` 时，按住手柄上下滑会被当成「滚动列表」，
   * pointermove 直接被浏览器取消（pointercancel），换位永远不生效。
   * 只有手柄禁手势，行内其它区域照常可以滑屏滚动。
   */
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;
  -webkit-touch-callout: none;
  -webkit-user-drag: none;
}

.art-column-row.is-locked .art-column-drag {
  cursor: not-allowed;
}

.art-column-name {
  overflow: hidden;
  font-size: 13px;
  color: var(--art-main);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.art-column-cell {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  line-height: 1.4;
  color: var(--art-sub);
  text-align: center;
}

/* el-checkbox 默认自带右外边距，会把勾选框顶偏 */
.art-column-cell :deep(.el-checkbox) {
  margin-right: 0;
}

/* 表头单元格跟随表头的正文色，不要被数据行的次要色压暗 */
.art-column-row--head .art-column-cell {
  color: var(--art-main);
}

/* 行尾「清空」与表头「清空」：纯文本按钮，避免再多一种按钮样式 */
.art-column-clear,
.art-column-clear-all {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0;
  font: inherit;
  color: var(--art-muted);
  cursor: pointer;
  background: none;
  border: 0;
}

.art-column-clear-all {
  font-size: 13px;
  font-weight: 400;
  color: var(--el-color-primary);
}

.art-column-clear:hover:not(:disabled),
.art-column-clear-all:hover:not(:disabled) {
  color: var(--el-color-danger);
}

.art-column-clear:disabled,
.art-column-clear-all:disabled {
  color: var(--el-text-color-disabled);
  cursor: not-allowed;
}

.art-column-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  align-items: center;
  justify-content: space-between;
}

/* 三个重置入口都是 link 按钮，el-button 默认的相邻左边距在这里多余 */
.art-column-footer-resets {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 10px;
  align-items: center;
}

.art-column-footer-resets :deep(.el-button) {
  margin-left: 0;
}

.art-column-reset-hint {
  font-size: 12px;
  color: var(--art-muted);
}

.art-column-footer-actions {
  display: flex;
  flex-shrink: 0;
  gap: 8px;
}

/* 弹窗挂在 body 上，内部结构拿不到 scoped 作用域，用 :global 兜住 */
/* 宽度已回到 el-dialog 默认值，不再需要按视口宽度兜底 */

:global(.art-column-dialog .el-dialog__body) {
  padding-top: 8px;
}

/*
 * 手机端：保持与桌面**同一套单行网格**，不再折成「列名一行、开关一行」。
 *
 * 折行的写法在 375px 屏上只能给四个开关各约 70px，标题被压到要换行、
 * 字号还得降到 11px，看着就是「排版错乱」；而折行后表头与数据行用的是两套
 * 相对位置，稍一错位就对不上。
 *
 * 现在改成：行宽给足（`min-width` 撑住 500px 的可读宽度），放不下就让
 * `.art-column-list` **横向滚动** —— 表头在同一个滚动容器里，永远跟着走。
 * 手指横滑看右侧的勾选框，比看一堆被压扁的标签强。
 */
@media (max-width: 768px) {
  .art-column-row {
    /* 首列是拖拽手柄：手指要按得准，26px 比桌面端的 18px 好按得多 */
    grid-template-columns: 26px minmax(96px, 1fr) 300px 32px;
    /* 保证列名有约 120px（≈9 个汉字）可用，超出的部分交给横向滚动 */
    min-width: 500px;
    gap: 8px;
    padding: 6px 4px;
  }

  /* 手柄的触控目标放大：图标跟随字号，可点区域撑满 26px 的网格列 */
  .art-column-drag {
    align-self: stretch;
    font-size: 16px;
  }

  /* 前三个开关等宽，最后一列（汇总展示，标题最长）吃掉剩余宽度 */
  .art-column-cells {
    grid-template-columns: 62px 62px 62px minmax(0, 1fr);
    gap: 4px;
  }

  .art-column-row--head {
    padding-bottom: 8px;
    font-size: 12px;
  }

  .art-column-cell {
    font-size: 12px;
    line-height: 1.3;
  }

  /* 弹窗放宽到「视口 - 16px」，并压缩左右内边距：省下的宽度全给列表 */
  :global(.art-column-dialog) {
    --el-dialog-width: calc(100vw - 16px);
  }

  :global(.art-column-dialog .el-dialog__body) {
    padding-right: 12px;
    padding-left: 12px;
  }
}
</style>
