<template>
  <div ref="rootRef" class="art-split" :style="style">
    <div class="art-split-aside">
      <slot name="aside" />
    </div>

    <!--
      拖拽手柄绝对定位在 12px 的间隙里：不占布局空间，所以开启前后页面宽度**完全一致**
      （这是「不动版式」的关键 —— 换成 flex 里的真实元素会把 12px 间隙变成 18~30px）。
    -->
    <div
      v-if="resizable"
      class="art-split-resizer"
      role="separator"
      :aria-orientation="'vertical'"
      :aria-valuenow="width"
      :aria-valuemin="minWidth"
      :aria-valuemax="effectiveMax"
      tabindex="0"
      @mousedown.prevent="onDragStart"
      @dblclick="resetWidth"
      @keydown.left.prevent="nudge(-16)"
      @keydown.right.prevent="nudge(16)"
    />

    <div class="art-split-main">
      <slot />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

/**
 * 左右两栏布局容器（左：树 / 分类导航，右：表格或表单）。
 *
 * 与「配置管理」页的两栏结构保持一致；窄屏（≤900px）自动改为上下堆叠。
 *
 * **拖动改宽**（默认开）：
 *  - 手柄落在原本的 12px 间隙里，开启前后布局尺寸不变，只是多了一个可抓的位置；
 *  - 宽度记在 localStorage（按路由区分），下次进同一页面还是上次的宽度；
 *  - 双击复位到 `asideWidth`；聚焦后左右方向键微调（每次 16px）；
 *  - 夹在 `minWidth` ~ `maxWidth` 之间：拉太窄树里的文字会挤成一列，拉太宽右侧表格就没地方了。
 */
const props = withDefaults(
  defineProps<{
    /** 初始宽度（也是双击复位值） */
    asideWidth?: string
    /** 可拖拽的最窄值（px） */
    minWidth?: number
    /** 可拖拽的最宽值（px） */
    maxWidth?: number
    /** 是否允许拖动（默认开；窄屏堆叠布局下不生效） */
    resizable?: boolean
    /** 宽度记忆的存储键；不传则按当前路由区分 */
    storageKey?: string
  }>(),
  { asideWidth: '248px', minWidth: 180, maxWidth: 480, resizable: true, storageKey: '' },
)

const route = useRoute()

const defaultWidth = computed(() => Number.parseInt(props.asideWidth, 10) || 248)
const storageKey = computed(() => props.storageKey || `cccms_split_width:${route.path}`)

function readStored(): number {
  try {
    const raw = localStorage.getItem(storageKey.value)
    const value = raw ? Number(raw) : Number.NaN
    return Number.isFinite(value) ? value : defaultWidth.value
  } catch {
    return defaultWidth.value
  }
}

const rootRef = ref<HTMLElement>()

/** 右栏至少留这么多像素，否则表格会被挤成一条线（拖动上限因此不能只看 maxWidth） */
const MIN_MAIN = 360
/** 上下堆叠的断点，与样式里的 @media 保持一致 */
const STACK_BREAKPOINT = 900

const effectiveMax = ref(props.maxWidth)

const width = ref(clamp(readStored()))

function clamp(value: number): number {
  return Math.min(effectiveMax.value, Math.max(props.minWidth, Math.round(value)))
}

/**
 * 按容器实际宽度收窄上限：内容区可能被 --art-container-width 限宽，
 * 也可能因为侧栏展开而变窄，这时 480px 的左栏会把右栏压没。
 */
function syncBounds(): void {
  const el = rootRef.value
  if (!el) return
  if (window.innerWidth <= STACK_BREAKPOINT) {
    effectiveMax.value = props.maxWidth
    return
  }
  const available = el.clientWidth - MIN_MAIN
  effectiveMax.value = Math.max(props.minWidth, Math.min(props.maxWidth, available))
  // 窗口从宽变窄时旧宽度可能越界，重新夹一次
  if (width.value > effectiveMax.value) {
    width.value = effectiveMax.value
    persist()
  }
}

// 同一路由内 drag 结束后窗口/侧栏变化仍要生效；keep-alive 下组件不重建，只能靠观察者
let observer: ResizeObserver | null = null
onMounted(() => {
  syncBounds()
  if (typeof ResizeObserver !== 'undefined' && rootRef.value) {
    observer = new ResizeObserver(() => syncBounds())
    observer.observe(rootRef.value)
  }
})

// keep-alive 下页面实例被复用，存储键变了（路由变了）要换成新页面的宽度
watch(storageKey, () => {
  width.value = clamp(readStored())
  syncBounds()
})

const style = computed(
  () =>
    ({
      '--art-split-aside': `${width.value}px`,
    }) as Record<string, string>,
)

/* ---- 拖动 ---- */
let startX = 0
let startWidth = 0

function onDragStart(event: MouseEvent): void {
  startX = event.clientX
  startWidth = width.value
  document.body.style.cursor = 'col-resize'
  // 拖动时禁止选中文字：否则整页会变蓝，松手后还留着选区
  document.body.style.userSelect = 'none'
  window.addEventListener('mousemove', onDragMove)
  window.addEventListener('mouseup', onDragEnd, { once: true })
}

function onDragMove(event: MouseEvent): void {
  width.value = clamp(startWidth + (event.clientX - startX))
}

function onDragEnd(): void {
  window.removeEventListener('mousemove', onDragMove)
  document.body.style.cursor = ''
  document.body.style.userSelect = ''
  persist()
}

function nudge(step: number): void {
  width.value = clamp(width.value + step)
  persist()
}

function resetWidth(): void {
  width.value = defaultWidth.value
  persist()
}

function persist(): void {
  try {
    localStorage.setItem(storageKey.value, String(width.value))
  } catch {
    // localStorage 不可用时忽略：宽度只在本次会话内有效
  }
}

// 组件被卸载（切页签）时如果还在拖，监听要摘掉，否则会一直改一个已经没了的 ref
onBeforeUnmount(() => {
  window.removeEventListener('mousemove', onDragMove)
  observer?.disconnect()
  observer = null
  document.body.style.cursor = ''
  document.body.style.userSelect = ''
})
</script>

<style scoped>
.art-split {
  position: relative;
  display: flex;
  flex: 1;
  gap: 12px;
  min-height: 0;
}

.art-split-aside {
  display: flex;
  flex: 0 0 var(--art-split-aside);
  min-height: 0;
}

.art-split-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}

/* 落在 12px 间隙正中（宽 6px），不参与 flex 布局 */
.art-split-resizer {
  position: absolute;
  top: 0;
  bottom: 0;
  left: calc(var(--art-split-aside) + 3px);
  z-index: 1;
  width: 6px;
  cursor: col-resize;
  background: transparent;
  border-radius: 3px;
  transition: background-color 0.15s ease;
}

.art-split-resizer:hover,
.art-split-resizer:focus-visible {
  background: var(--el-color-primary-light-5);
  outline: none;
}

@media (max-width: 900px) {
  .art-split {
    flex-direction: column;
    overflow-y: auto;
  }

  .art-split-aside {
    flex: 0 0 auto;
    max-height: 260px;
  }

  .art-split-main {
    flex: 1 0 auto;
  }

  /* 上下堆叠时左右拖拽没有意义，直接把整条手柄藏掉 */
  .art-split-resizer {
    display: none;
  }
}
</style>
