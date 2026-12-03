<template>
  <div class="tagbar" :class="`is-${setting.theme.tabStyle}`">
    <!-- ref 用于「激活标签自动滚入视口」：页签开多了以后，新打开的标签在视口外，
         用户点完菜单看不到任何变化，会以为按钮失灵 -->
    <el-scrollbar ref="scrollRef" class="tagbar-scroll">
      <div class="tagbar-list">
        <div
          v-for="(tab, index) in worktab.tabs"
          :key="tab.path"
          class="tagbar-item"
          :class="{
            'is-active': worktab.active === tab.path,
            'is-dragging': dragIndex === index,
            'is-drag-over': dragOverIndex === index && dragIndex !== index,
          }"
          :draggable="!tab.pinned && !isTouch"
          @click="go(tab.path)"
          @contextmenu.prevent="openContextMenu($event, tab.path)"
          @dragstart="onDragStart(index, $event)"
          @dragover.prevent="dragOverIndex = index"
          @drop.prevent="onDrop(index)"
          @dragend="onDragEnd"
          @touchstart="onTouchStart($event, tab.path)"
          @touchmove="onTouchMove"
          @touchend="onTouchEnd"
          @touchcancel="onTouchEnd"
        >
          <el-icon v-if="tab.icon" :size="13" class="tagbar-item-icon">
            <ArtIcon :name="tab.icon" />
          </el-icon>
          <span class="tagbar-item-text">{{
            tab.path === HOME_PATH ? t('core.layout.home') : translateTitle(tab.title)
          }}</span>
          <el-icon v-if="!tab.pinned" class="tagbar-item-close" :size="12" @click.stop="close(tab.path)">
            <i class="ri-close-line" />
          </el-icon>
        </div>
      </div>
    </el-scrollbar>

    <div class="tagbar-extra">
      <!-- 收藏当前标签页：与顶栏快捷导航共用同一份收藏（store 层同步） -->
      <el-tooltip
        v-if="canFavorite"
        :content="activeFavorite ? t('core.layout.tagbar.favoriteRemove') : t('core.layout.tagbar.favoriteAdd')"
        placement="bottom"
      >
        <el-button text circle size="small" :class="{ 'is-favorite': activeFavorite }" @click="toggleFavoriteActive">
          <el-icon :size="15">
            <i class="ri-star-fill" v-if="activeFavorite" />
            <i class="ri-star-line" v-else />
          </el-icon>
        </el-button>
      </el-tooltip>

      <el-tooltip :content="t('core.layout.refreshPage')" placement="bottom">
        <el-button text circle size="small" @click="refreshActive">
          <el-icon :size="15"><i class="ri-refresh-line" /></el-icon>
        </el-button>
      </el-tooltip>

      <el-dropdown trigger="click" @command="onDropdownCommand">
        <el-button text circle size="small">
          <el-icon :size="15"><i class="ri-more-2-fill" /></el-icon>
        </el-button>
        <template #dropdown>
          <el-dropdown-menu>
            <!-- 触屏上 HTML5 拖拽不可用（见模板里的 draggable 条件），排序靠这两项 -->
            <el-dropdown-item command="moveLeft" :disabled="!canActive.moveLeft">
              {{ t('core.layout.tagbar.moveLeft') }}
            </el-dropdown-item>
            <el-dropdown-item command="moveRight" :disabled="!canActive.moveRight">
              {{ t('core.layout.tagbar.moveRight') }}
            </el-dropdown-item>
            <el-dropdown-item command="closeOthers" divided :disabled="!canActive.closeOthers">
              {{ t('core.layout.tagbar.closeOthers') }}
            </el-dropdown-item>
            <el-dropdown-item command="closeLeft" :disabled="!canActive.closeLeft">
              {{ t('core.layout.tagbar.closeLeft') }}
            </el-dropdown-item>
            <el-dropdown-item command="closeRight" :disabled="!canActive.closeRight">
              {{ t('core.layout.tagbar.closeRight') }}
            </el-dropdown-item>
            <el-dropdown-item command="closeAll" divided :disabled="!worktab.canCloseAll">
              {{ t('core.layout.tagbar.closeAll') }}
            </el-dropdown-item>
          </el-dropdown-menu>
        </template>
      </el-dropdown>
    </div>

    <teleport to="body">
      <ul v-if="contextVisible" class="tagbar-context" :style="{ left: `${contextPos.x}px`, top: `${contextPos.y}px` }">
        <li @click="runContext('refresh')">{{ t('core.layout.tagbar.refresh') }}</li>
        <li v-if="contextPinnable" @click="runContext('pin')">
          {{ contextPinned ? t('core.layout.tagbar.unpin') : t('core.layout.tagbar.pin') }}
        </li>
        <li :class="{ 'is-disabled': !contextCan.moveLeft }" @click="runContext('moveLeft')">
          {{ t('core.layout.tagbar.moveLeft') }}
        </li>
        <li :class="{ 'is-disabled': !contextCan.moveRight }" @click="runContext('moveRight')">
          {{ t('core.layout.tagbar.moveRight') }}
        </li>
        <!-- 不可用的项置灰而不是隐藏：菜单项位置固定，用户不会「这次怎么少了两项」 -->
        <li :class="{ 'is-disabled': contextPinned }" @click="runContext('close')">
          {{ t('core.layout.tagbar.close') }}
        </li>
        <li :class="{ 'is-disabled': !contextCan.closeOthers }" @click="runContext('closeOthers')">
          {{ t('core.layout.tagbar.closeOthers') }}
        </li>
        <li :class="{ 'is-disabled': !contextCan.closeLeft }" @click="runContext('closeLeft')">
          {{ t('core.layout.tagbar.closeLeft') }}
        </li>
        <li :class="{ 'is-disabled': !contextCan.closeRight }" @click="runContext('closeRight')">
          {{ t('core.layout.tagbar.closeRight') }}
        </li>
        <li :class="{ 'is-disabled': !worktab.canCloseAll }" @click="runContext('closeAll')">
          {{ t('core.layout.tagbar.closeAll') }}
        </li>
      </ul>
    </teleport>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import ArtIcon from '@/components/core/ArtIcon.vue'
import { useBreakpoint } from '@/composables/useBreakpoint'
import { translateTitle } from '@/locales/title'
import { useMenuStore } from '@/stores/menu'
import { useSettingStore } from '@/stores/setting'
import { HOME_PATH, useWorktabStore } from '@/stores/worktab'

const { t } = useI18n({ useScope: 'global' })

/**
 * 触屏上 HTML5 拖拽不触发事件，`:draggable` 打开只会让长按选中文字，
 * 所以直接关掉；排序改由「更多 / 长按菜单」里的左移右移完成。
 */
const { isTouch } = useBreakpoint()

const router = useRouter()
const worktab = useWorktabStore()
const menuStore = useMenuStore()
const setting = useSettingStore()

/** 当前标签页是否可收藏：不在菜单里的页面（如个人中心）没有菜单项，无从收藏 */
const canFavorite = computed(() => menuStore.flatMenus.some((item) => item.path === worktab.active))
const activeFavorite = computed(() => menuStore.isFavorite(worktab.active))

function toggleFavoriteActive(): void {
  menuStore.toggleFavorite(worktab.active)
}

/* ---------------- 右键菜单 ---------------- */
const contextVisible = ref(false)
const contextPos = reactive({ x: 0, y: 0 })
const contextTarget = ref<string>('')

const contextPinnable = computed(() => contextTarget.value !== HOME_PATH)
const contextPinned = computed(() => worktab.tabs.find((t) => t.path === contextTarget.value)?.pinned ?? false)

/**
 * 标签能否左/右移。
 *
 * 判定交给 `worktab.reorder()` 的同一套规则（固定标签不参与排序），
 * 这里只负责把「不能移」的情况提前反映成置灰，避免点了没反应。
 */
function canMove(path: string, step: -1 | 1): boolean {
  const index = worktab.tabs.findIndex((item) => item.path === path)
  const target = index + step
  if (index < 0 || target < 0 || target >= worktab.tabs.length) {
    return false
  }
  return !worktab.tabs[index].pinned && !worktab.tabs[target].pinned
}

/** 右键目标标签的相对可用性（与下拉菜单用的是同一套判定，只是目标不同） */
const contextCan = computed(() => ({
  closeOthers: worktab.canCloseOthers(contextTarget.value),
  closeLeft: worktab.canCloseLeft(contextTarget.value),
  closeRight: worktab.canCloseRight(contextTarget.value),
  moveLeft: canMove(contextTarget.value, -1),
  moveRight: canMove(contextTarget.value, 1),
}))

/** 右上角「更多」下拉的相对可用性：目标为当前激活标签 */
const canActive = computed(() => ({
  closeOthers: worktab.canCloseOthers(worktab.active),
  closeLeft: worktab.canCloseLeft(worktab.active),
  closeRight: worktab.canCloseRight(worktab.active),
  moveLeft: canMove(worktab.active, -1),
  moveRight: canMove(worktab.active, 1),
}))

function go(path: string): void {
  worktab.setActive(path)
  if (router.currentRoute.value.path !== path) {
    router.push(path)
  }
}

function close(path: string): void {
  const next = worktab.closeTab(path)
  if (next) {
    go(next)
  }
}

/** 刷新当前标签页（移出 keep-alive include + 变更组件 key，让页面重新挂载） */
function refreshActive(): void {
  void worktab.refreshActive()
}

/**
 * 打开标签菜单。
 *
 * 参数只取坐标（而不是完整的 MouseEvent）：桌面走 `contextmenu`，
 * 触屏走「长按 500ms」，两条路都只需要一个位置。
 */
function openContextMenu(point: { clientX: number; clientY: number }, path: string): void {
  contextTarget.value = path
  // 贴边时把菜单往回收，否则在窗口右/下边缘右键会有一半在视口外，点不到
  // （高度按 9 项估：刷新 / 固定 / 左移 / 右移 / 关闭 / 关闭其他 / 左 / 右 / 全部）
  const width = 150
  const height = 320
  contextPos.x = Math.min(point.clientX, window.innerWidth - width)
  contextPos.y = Math.min(point.clientY, window.innerHeight - height)
  contextVisible.value = true
}

/* ---------------- 触屏长按（右键菜单的替代） ---------------- */
/**
 * 触屏没有右键：长按 500ms 弹出同一个菜单。
 *
 * 两个必须处理的细节：
 *  - 手指移动超过 10px 视为横向滚动页签，取消计时（否则滑一下就会误弹菜单）；
 *  - 菜单弹出后浏览器仍会补一个 click，而 `document` 上的「点任意处关闭」会立刻把菜单关掉，
 *    所以在 touchend 里 preventDefault 吞掉这次合成点击。
 */
let pressTimer: number | undefined
let pressStart = { clientX: 0, clientY: 0 }

function clearPressTimer(): void {
  if (pressTimer !== undefined) {
    window.clearTimeout(pressTimer)
    pressTimer = undefined
  }
}

function onTouchStart(event: TouchEvent, path: string): void {
  const touch = event.touches[0]
  if (!touch) {
    return
  }
  pressStart = { clientX: touch.clientX, clientY: touch.clientY }
  clearPressTimer()
  pressTimer = window.setTimeout(() => {
    pressTimer = undefined
    openContextMenu(pressStart, path)
  }, 500)
}

function onTouchMove(event: TouchEvent): void {
  const touch = event.touches[0]
  if (!touch || pressTimer === undefined) {
    return
  }
  if (Math.abs(touch.clientX - pressStart.clientX) > 10 || Math.abs(touch.clientY - pressStart.clientY) > 10) {
    clearPressTimer()
  }
}

function onTouchEnd(event: TouchEvent): void {
  // 计时器已归零 = 长按刚刚生效，吞掉随后合成的 click
  if (pressTimer === undefined) {
    event.preventDefault()
  }
  clearPressTimer()
}

function hideContextMenu(): void {
  contextVisible.value = false
}

function runContext(command: string): void {
  hideContextMenu()
  if (isDisabled(command)) {
    return
  }
  apply(command, contextTarget.value)
}

function isDisabled(command: string): boolean {
  switch (command) {
    case 'close':
      return contextPinned.value
    case 'closeOthers':
      return !contextCan.value.closeOthers
    case 'closeLeft':
      return !contextCan.value.closeLeft
    case 'closeRight':
      return !contextCan.value.closeRight
    case 'closeAll':
      return !worktab.canCloseAll
    case 'moveLeft':
      return !contextCan.value.moveLeft
    case 'moveRight':
      return !contextCan.value.moveRight
    default:
      return false
  }
}

function onDropdownCommand(command: string | number | object): void {
  apply(String(command), worktab.active)
}

function apply(command: string, path: string): void {
  switch (command) {
    case 'refresh':
      void worktab.refresh(path)
      break
    case 'pin':
      worktab.togglePin(path)
      break
    case 'close':
      close(path)
      break
    case 'closeOthers':
      worktab.closeOthers(path)
      go(path)
      break
    case 'closeLeft':
      worktab.closeLeft(path)
      break
    case 'closeRight':
      worktab.closeRight(path)
      break
    case 'closeAll':
      go(worktab.closeAll())
      break
    // 触屏上的排序入口：拖拽在移动端不可用，改成一次移一位
    case 'moveLeft':
    case 'moveRight': {
      const index = worktab.tabs.findIndex((item) => item.path === path)
      if (index >= 0) {
        worktab.reorder(index, index + (command === 'moveLeft' ? -1 : 1))
      }
      break
    }
    default:
      break
  }
}

/* ---------------- 拖拽排序 ---------------- */
const dragIndex = ref(-1)
const dragOverIndex = ref(-1)

function onDragStart(index: number, event: DragEvent): void {
  dragIndex.value = index
  // Firefox 必须 setData 才会触发 drag；内容用不上，给个占位即可
  event.dataTransfer?.setData('text/plain', String(index))
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
  }
}

function onDrop(index: number): void {
  if (dragIndex.value >= 0) {
    worktab.reorder(dragIndex.value, index)
  }
  onDragEnd()
}

function onDragEnd(): void {
  dragIndex.value = -1
  dragOverIndex.value = -1
}

/* ---------------- 激活标签滚入视口 ---------------- */
interface ScrollbarExpose {
  wrapRef?: HTMLElement
  setScrollLeft?: (value: number) => void
  update?: () => void
}
const scrollRef = ref<ScrollbarExpose | null>(null)

/**
 * 只在「确实越界」时滚动。
 *
 * 每次激活都居中会让相邻标签之间的点击产生一次轻微位移，眼睛很难受；
 * 而完全不滚，则第 10 个以后打开的标签根本看不见。
 */
async function scrollActiveIntoView(behavior: ScrollBehavior = 'smooth'): Promise<void> {
  await nextTick()
  const wrap = scrollRef.value?.wrapRef
  if (!wrap) {
    return
  }
  const el = wrap.querySelector<HTMLElement>('.tagbar-item.is-active')
  if (!el) {
    return
  }
  const left = el.offsetLeft
  const right = left + el.offsetWidth
  const viewLeft = wrap.scrollLeft
  const viewRight = viewLeft + wrap.clientWidth
  const padding = 8
  if (left < viewLeft) {
    wrap.scrollTo({ left: Math.max(left - padding, 0), behavior })
  } else if (right > viewRight) {
    wrap.scrollTo({ left: right - wrap.clientWidth + padding, behavior })
  }
}

watch([() => worktab.active, () => worktab.tabs.length], () => {
  void scrollActiveIntoView()
})

onMounted(() => {
  document.addEventListener('click', hideContextMenu)
  void scrollActiveIntoView('auto')
})

onBeforeUnmount(() => {
  document.removeEventListener('click', hideContextMenu)
  clearPressTimer()
})
</script>

<style scoped>
.tagbar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  height: var(--art-tagbar-height);
  padding: 0 8px;
  background: var(--art-header-bg);
  /* 与顶栏共用「顶栏区」令牌：切到通栏 / 浮层时两段的分隔线一起收掉，否则会出现
     「顶栏无边框、页签条有边框」的半截线条 */
  border-bottom: 1px solid var(--art-header-border);
}

.tagbar-scroll {
  flex: 1;
  height: 100%;
  min-width: 0;
}

/* 标签只做横向滚动：纵向永远不该出现滚动条。
   （内容高度 = 4 + 28 + 4 = 36px < 40 - 1px 边框，纵向放得下） */
.tagbar-scroll :deep(.el-scrollbar__wrap) {
  overflow-y: hidden;
}

.tagbar-list {
  display: flex;
  gap: 6px;
  align-items: center;
  padding: 4px 0;
}

.tagbar-item {
  display: flex;
  flex-shrink: 0;
  gap: 5px;
  align-items: center;
  height: 28px;
  padding: 0 10px;
  font-size: 13px;
  color: var(--art-sub);
  cursor: pointer;
  background: var(--art-hover-bg);
  border: 1px solid transparent;
  border-radius: calc(var(--art-radius) - 3px);
  transition: all 0.15s ease;
  user-select: none;
}

.tagbar-item:hover {
  color: var(--el-color-primary);
}

.tagbar-item.is-active {
  font-weight: 500;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
  border-color: var(--el-color-primary-light-7);
}

/* ---- 页签风格（设置抽屉可切；`is-default` 不写任何规则，等于上面的现状样式） ---- */

/* 卡片：每个页签都是独立卡片，选中项换成卡片底色浮起 */
.tagbar.is-card .tagbar-item {
  background: transparent;
  border-color: var(--art-card-border);
  box-shadow: var(--art-shadow-1);
}

.tagbar.is-card .tagbar-item.is-active {
  background: var(--art-card-bg);
  border-color: var(--el-color-primary-light-5);
  box-shadow: var(--art-shadow-2);
}

/* 圆点：不铺底色，选中项只加一颗主色圆点 + 加粗（圆点用伪元素，不动 DOM） */
.tagbar.is-dot .tagbar-item,
.tagbar.is-dot .tagbar-item.is-active {
  background: transparent;
  border-color: transparent;
}

.tagbar.is-dot .tagbar-item.is-active {
  font-weight: 600;
}

.tagbar.is-dot .tagbar-item.is-active::before {
  flex-shrink: 0;
  width: 5px;
  height: 5px;
  content: '';
  background: var(--el-color-primary);
  border-radius: 50%;
}

/* 拖拽反馈：拖动中的半透明，落点用左侧竖线表示插入位置（只改透明度与描边，不动排版） */
.tagbar-item.is-dragging {
  opacity: 0.4;
}

.tagbar-item.is-drag-over,
.tagbar.is-card .tagbar-item.is-drag-over {
  box-shadow: inset 2px 0 0 var(--el-color-primary);
}

.tagbar-item-text {
  max-width: 130px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.tagbar-item-close {
  border-radius: 50%;
  transition: background 0.15s ease;
}

.tagbar-item-close:hover {
  color: #fff;
  background: var(--el-color-danger);
}

.tagbar-extra {
  display: flex;
  flex-shrink: 0;
  gap: 2px;
  align-items: center;
  padding-left: 6px;
}

/* 已收藏：金色实心星 + 悬停底色，与未收藏（灰色轮廓星）一眼可辨 */
.tagbar-extra .is-favorite {
  color: var(--art-warning);
  background: var(--art-hover-bg);
}

.tagbar-context {
  position: fixed;
  z-index: 3000;
  min-width: 130px;
  padding: 4px;
  margin: 0;
  font-size: 13px;
  list-style: none;
  background: var(--art-card-bg);
  border: 1px solid var(--art-card-border);
  border-radius: var(--art-radius);
  box-shadow: var(--art-shadow-2);
}

.tagbar-context li {
  padding: 7px 12px;
  color: var(--art-sub);
  cursor: pointer;
  border-radius: calc(var(--art-radius) - 4px);
}

.tagbar-context li:hover {
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

.tagbar-context li.is-disabled {
  color: var(--art-muted);
  cursor: not-allowed;
  opacity: 0.5;
  background: transparent;
}
</style>
