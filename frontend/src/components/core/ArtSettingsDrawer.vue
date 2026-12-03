<template>
  <el-drawer
    v-model="visible"
    :title="t('core.setting.title')"
    :size="settingsSize"
    :direction="drawerDirection"
    append-to-body
  >
    <!-- 主题外观：影响全局观感的三项 -->
    <div class="setting-group">
      <div class="setting-group-title">{{ t('core.setting.groupAppearance') }}</div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.mode') }}</div>
        <el-segmented v-model="mode" :options="MODE_OPTIONS" block />
      </div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.primary') }}</div>
        <div class="setting-colors">
          <button
            v-for="c in PRESET_COLORS"
            :key="c.value"
            class="setting-color"
            :class="{ 'is-active': isCurrent(c.value) }"
            :style="{ background: c.value }"
            :title="c.name"
            type="button"
            @click="setting.setPrimary(c.value)"
          />
          <el-color-picker
            :model-value="setting.theme.primary"
            :predefine="PRESET_COLORS.map((c) => c.value)"
            @change="onCustomColor"
          />
        </div>
      </div>

      <div class="setting-item is-inline">
        <div class="setting-item-label">
          {{ t('core.setting.radius') }}
          <span class="setting-item-value">{{ setting.theme.radius }}px</span>
        </div>
        <el-slider
          class="setting-slider"
          :model-value="setting.theme.radius"
          :min="0"
          :max="20"
          :step="1"
          :show-tooltip="false"
          @input="setting.setRadius"
        />
      </div>
    </div>

    <el-divider class="setting-divider" />

    <!-- 布局：尺寸类统一成「左标题 + 右窄滑杆」 -->
    <div class="setting-group">
      <div class="setting-group-title">{{ t('core.setting.groupLayout') }}</div>

      <div class="setting-item is-inline">
        <div class="setting-item-label">
          {{ t('core.setting.sidebarWidth') }}
          <span class="setting-item-value">{{ setting.theme.sidebarWidth }}px</span>
        </div>
        <el-slider
          class="setting-slider"
          :model-value="setting.theme.sidebarWidth"
          :min="180"
          :max="320"
          :step="10"
          :show-tooltip="false"
          @input="setting.setSidebarWidth"
        />
      </div>

      <div class="setting-item is-inline">
        <div class="setting-item-label">
          {{ t('core.setting.headerHeight') }}
          <span class="setting-item-value">{{ setting.theme.headerHeight }}px</span>
        </div>
        <el-slider
          class="setting-slider"
          :model-value="setting.theme.headerHeight"
          :min="48"
          :max="72"
          :step="4"
          :show-tooltip="false"
          @input="setting.setHeaderHeight"
        />
      </div>

      <div class="setting-item is-inline">
        <div class="setting-item-label">
          {{ t('core.setting.containerWidth') }}
          <span class="setting-item-value">
            {{ setting.theme.containerWidth > 0 ? `${setting.theme.containerWidth}px` : t('core.setting.fullWidth') }}
          </span>
        </div>
        <el-slider
          class="setting-slider"
          :model-value="setting.theme.containerWidth"
          :min="0"
          :max="2400"
          :step="120"
          :show-tooltip="false"
          @input="setting.setContainerWidth"
        />
      </div>

      <div class="setting-item is-inline">
        <div class="setting-item-label">
          {{ t('core.setting.contentPadding') }}
          <span class="setting-item-value">{{ setting.theme.contentPadding }}px</span>
        </div>
        <!-- 步长 1：留白是按视觉微调的，步长 4 会跳掉 10px 这类中间值 -->
        <el-slider
          class="setting-slider"
          :model-value="setting.theme.contentPadding"
          :min="0"
          :max="32"
          :step="1"
          :show-tooltip="false"
          @input="setting.setContentPadding"
        />
      </div>
    </div>

    <el-divider class="setting-divider" />

    <!-- 配色与风格：只改颜色 / 边框 / 阴影，不动尺寸 -->
    <div class="setting-group">
      <div class="setting-group-title">{{ t('core.setting.groupStyle') }}</div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.sidebar') }}</div>
        <el-segmented v-model="sidebar" :options="SIDEBAR_OPTIONS" block />
      </div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.headerStyle') }}</div>
        <el-segmented v-model="headerStyle" :options="HEADER_OPTIONS" block />
      </div>

      <div class="setting-item">
        <div class="setting-item-row">
          <div class="setting-item-label">{{ t('core.setting.sideUniqueOpen') }}</div>
          <el-switch :model-value="setting.theme.sideUniqueOpen" size="small" @change="onSideUniqueOpen" />
        </div>
        <p class="setting-tip">{{ t('core.setting.sideUniqueOpenTip') }}</p>
      </div>
    </div>

    <el-divider class="setting-divider" />

    <!-- 页签：显隐是后台配置的本地覆盖，风格只改底色 / 描边 -->
    <div class="setting-group">
      <div class="setting-group-title">{{ t('core.setting.groupTabs') }}</div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.tabsView') }}</div>
        <el-segmented v-model="tabsView" :options="TABS_VIEW_OPTIONS" block />
      </div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.tabStyle') }}</div>
        <el-segmented v-model="tabStyle" :options="TAB_STYLE_OPTIONS" block />
      </div>
    </div>

    <el-divider class="setting-divider" />

    <!-- 动效与显示 -->
    <div class="setting-group">
      <div class="setting-group-title">{{ t('core.setting.groupMotion') }}</div>

      <div class="setting-item">
        <div class="setting-item-label">{{ t('core.setting.transition') }}</div>
        <el-segmented v-model="transition" :options="TRANSITION_OPTIONS" block />
      </div>

      <div class="setting-item">
        <div class="setting-item-row">
          <div class="setting-item-label">{{ t('core.setting.reduceMotion') }}</div>
          <el-switch :model-value="setting.theme.reduceMotion" size="small" @change="onReduceMotion" />
        </div>
        <p class="setting-tip">{{ t('core.setting.reduceMotionTip') }}</p>
      </div>

      <div class="setting-item">
        <div class="setting-item-row">
          <div class="setting-item-label">{{ t('core.setting.grayscale') }}</div>
          <el-switch :model-value="setting.theme.grayscale" size="small" @change="onGrayscale" />
        </div>
      </div>
    </div>

    <el-divider class="setting-divider" />

    <p class="setting-hint">
      {{ setting.hasOwnPref ? t('core.setting.ownPref') : t('core.setting.systemPref') }}
    </p>
    <div class="setting-actions">
      <!-- 两个「重置」语义不同：「恢复默认」回到代码里的 DEFAULT_THEME，
           「系统默认」回到后台下发的 ui.* 默认值 -->
      <el-button class="setting-reset" type="primary" plain @click="onResetDefault">
        {{ t('core.setting.resetDefault') }}
      </el-button>
      <el-button class="setting-reset" @click="onResetToSystem">{{ t('core.setting.resetToSystem') }}</el-button>
    </div>
  </el-drawer>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import {
  PRESET_COLORS,
  type HeaderStyle,
  type PageTransition,
  type SidebarTone,
  type TabStyle,
  type TabsView,
  type ThemeMode,
} from '@/utils/theme'
import { useAppStore } from '@/stores/app'
import { useSettingStore } from '@/stores/setting'
import { useBreakpoint } from '@/composables/useBreakpoint'

const { t } = useI18n({ useScope: 'global' })

/**
 * 手机端铺满并从底部弹出：360px 的右侧抽屉在 375px 屏上几乎等于全屏，
 * 但从右侧滑出会让人以为「只是侧栏」，从底部上滑更符合移动端设置面板的心智。
 */
const { drawerSize, drawerDirection } = useBreakpoint()
const settingsSize = drawerSize(360)

const visible = defineModel<boolean>({ required: true })

const setting = useSettingStore()
const appStore = useAppStore()

/** 清除本机偏好，回到后台下发的默认主题 */
function onResetToSystem(): void {
  setting.resetToSystem(appStore.config.ui)
}

/** 「系统」放第一个：它是默认档，也是最常被选中的一档 */
const MODE_OPTIONS = computed(() => [
  { label: t('core.setting.auto'), value: 'auto' },
  { label: t('core.setting.light'), value: 'light' },
  { label: t('core.setting.dark'), value: 'dark' },
])

const mode = computed<ThemeMode>({
  get: () => setting.theme.mode,
  set: (value) => setting.setMode(value),
})

function isCurrent(color: string): boolean {
  return setting.theme.primary.toLowerCase() === color.toLowerCase()
}

function onCustomColor(value: string | null): void {
  if (value) {
    setting.setPrimary(value)
  }
}

const SIDEBAR_OPTIONS = computed(() => [
  { label: t('core.setting.sidebarAuto'), value: 'auto' },
  { label: t('core.setting.sidebarLight'), value: 'light' },
  { label: t('core.setting.sidebarDark'), value: 'dark' },
])

const sidebar = computed<SidebarTone>({
  get: () => setting.theme.sidebar,
  set: (value) => setting.setSidebar(value),
})

/** 顶栏三档：只改颜色 / 边框 / 阴影，不动高度与内边距 */
const HEADER_OPTIONS = computed(() => [
  { label: t('core.setting.headerPlain'), value: 'plain' },
  { label: t('core.setting.headerFlush'), value: 'flush' },
  { label: t('core.setting.headerFloat'), value: 'float' },
])

const headerStyle = computed<HeaderStyle>({
  get: () => setting.theme.headerStyle,
  set: (value) => setting.setHeaderStyle(value),
})

function onSideUniqueOpen(value: string | number | boolean): void {
  setting.setSideUniqueOpen(Boolean(value))
}

/** 页面切换动画三档：滑入（默认）/ 淡入 / 无 */
const TRANSITION_OPTIONS = computed(() => [
  { label: t('core.setting.transitionSlide'), value: 'fade-slide' },
  { label: t('core.setting.transitionFade'), value: 'fade' },
  { label: t('core.setting.transitionNone'), value: 'none' },
])

const transition = computed<PageTransition>({
  get: () => setting.theme.transition,
  set: (value) => setting.setTransition(value),
})

/** 页签栏两档：默认显示，不跟随后台配置 */
const TABS_VIEW_OPTIONS = computed(() => [
  { label: t('core.setting.tabsViewShow'), value: 'show' },
  { label: t('core.setting.tabsViewHide'), value: 'hide' },
])

const tabsView = computed<TabsView>({
  get: () => setting.theme.tabsView,
  set: (value) => setting.setTabsView(value),
})

/** 页签风格三档：只改底色 / 描边 / 圆点，不动高度与间距 */
const TAB_STYLE_OPTIONS = computed(() => [
  { label: t('core.setting.tabStyleDefault'), value: 'default' },
  { label: t('core.setting.tabStyleCard'), value: 'card' },
  { label: t('core.setting.tabStyleDot'), value: 'dot' },
])

const tabStyle = computed<TabStyle>({
  get: () => setting.theme.tabStyle,
  set: (value) => setting.setTabStyle(value),
})

/** el-switch 的 change 事件给的是 string | number | boolean */
function onReduceMotion(value: string | number | boolean): void {
  setting.setReduceMotion(Boolean(value))
}

function onGrayscale(value: string | number | boolean): void {
  setting.setGrayscale(Boolean(value))
}

/** 恢复代码里的默认外观（不清空 localStorage，而是把默认值写回去，刷新后仍是默认态） */
function onResetDefault(): void {
  setting.resetAll()
  ElMessage.success(t('core.setting.resetDefaultDone'))
}
</script>

<style scoped>
/* ---- 分组：层级只靠「组标题 + 分隔线」，不加卡片与底色 ---- */
.setting-group-title {
  margin-bottom: 16px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-sub);
}

.setting-divider {
  margin: 20px 0;
}

/* ---- 配置项 ---- */
.setting-item {
  margin-bottom: 18px;
}

.setting-item:last-child {
  margin-bottom: 0;
}

/* 行式（滑杆 / 开关）：左标题、右控件 */
.setting-item.is-inline {
  display: flex;
  gap: 16px;
  align-items: center;
}

.setting-item-label {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  font-size: 13px;
  color: var(--art-sub);
}

/* 堆叠式（段控）：标题与控件上下排 */
.setting-item > .setting-item-label {
  margin-bottom: 10px;
}

.setting-item.is-inline > .setting-item-label {
  flex: 1;
  margin-bottom: 0;
}

/* 带说明的开关行：标题 + 开关一行，说明另起一行 */
.setting-item-row {
  display: flex;
  gap: 16px;
  align-items: center;
}

.setting-item-row > .setting-item-label {
  flex: 1;
}

.setting-item-value {
  font-size: 12px;
  color: var(--art-muted);
}

/* 尺寸滑杆固定窄宽：数值已经写在左侧标题上，关掉气泡避免遮挡 */
.setting-slider {
  flex-shrink: 0;
  width: 110px;
}

.setting-tip {
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--art-muted);
}

/* ---- 主色色块 ---- */
.setting-colors {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}

.setting-color {
  width: 24px;
  height: 24px;
  padding: 0;
  cursor: pointer;
  border: 2px solid transparent;
  border-radius: 6px;
  outline: none;
  transition: transform 0.15s ease;
}

.setting-color:hover {
  transform: scale(1.1);
}

.setting-color.is-active {
  border-color: var(--art-main);
}

.setting-hint {
  margin: 0 0 10px;
  font-size: 12px;
  color: var(--art-muted);
}

.setting-actions {
  display: flex;
  gap: 8px;
}

.setting-reset {
  flex: 1;
}
</style>
