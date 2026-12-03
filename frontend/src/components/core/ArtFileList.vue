<template>
  <div class="art-file-list" :class="`is-${view}`">
    <!-- 工具条交给页面：视图切换、排序、上传入口都是页面的事，组件只负责渲染列表 -->
    <div v-if="$slots.toolbar" class="art-file-toolbar">
      <slot name="toolbar" />
    </div>

    <div v-if="loading" v-loading="true" class="art-file-loading" />

    <el-empty
      v-else-if="!items.length && !uploads.length"
      :description="emptyText || t('core.table.empty')"
      :image-size="70"
    />

    <div v-else class="art-file-items">
      <div
        v-for="item in items"
        :key="item.id"
        class="art-file-item"
        :class="{ 'is-checked': isSelected(item) }"
        :title="item.name"
        @click="onClick(item)"
        @dblclick="emit('open', item)"
        @contextmenu.prevent="openMenu($event, item)"
      >
        <el-checkbox
          v-if="selectable"
          class="art-file-check"
          :model-value="isSelected(item)"
          @click.stop
          @change="toggle(item)"
        />

        <el-image
          v-if="isImage(item)"
          :src="item.thumb || item.url"
          fit="cover"
          class="art-file-thumb"
          :preview-src-list="preview && !selectable ? imageList : []"
          :initial-index="imageIndex(item)"
          preview-teleported
          @click="onThumbClick($event, item)"
        />
        <!-- 视频：只显示截帧封面 + 播放角标；封面不参与图片预览列表（点开应该是视频不是图） -->
        <div v-else-if="isVideoThumb(item)" class="art-file-thumb-wrap" @click="onThumbClick($event, item)">
          <el-image :src="item.thumb" fit="cover" class="art-file-thumb" />
          <span class="art-file-play"><i class="ri-play-fill" /></span>
        </div>
        <div v-else class="art-file-thumb is-ext" :style="{ color: extColor(item) }">
          <span class="art-file-ext">{{ extOf(item) }}</span>
        </div>

        <div class="art-file-foot">
          <div class="art-file-meta">
            <span class="art-file-name">{{ item.name }}</span>
            <span class="art-file-sub">{{ subText(item) }}</span>
          </div>

          <!-- 操作按钮跟着标题走：压在缩略图上会挡住封面（尤其是深色视频帧），也更容易误点 -->
          <div class="art-file-actions">
            <slot name="actions" :item="item" />
          </div>
        </div>
      </div>

      <!--
        上传中的占位卡片：排在真实条目之后，用户能直接预判「传完会出现在这个位置」，
        比在网格外面单摆一条进度条直观。进度由页面维护，组件只负责渲染。
      -->
      <div v-for="task in uploads" :key="`upload-${task.uid}`" class="art-file-item is-uploading" :title="task.name">
        <div class="art-file-thumb is-uploading">
          <span class="art-file-upload-percent">{{ task.percent }}%</span>
          <span class="art-file-upload-bar" :style="{ width: `${task.percent}%` }" />
        </div>

        <div class="art-file-foot">
          <div class="art-file-meta">
            <span class="art-file-name">{{ task.name }}</span>
            <span class="art-file-sub">{{ uploadSubText(task) }}</span>
          </div>
        </div>
      </div>
    </div>

    <!--
      分页：与 ArtTable 的口径一致（`v-model:page` 双向绑定、`limit` + `total` 由页面给）。
      默认关闭，老页面（附件库 / 素材）不受影响；开启后即使只有一页也会渲染，
      页面不用再自己算「要不要显示分页器」，列表长度一眼可见。
    -->
    <div v-if="pagination" class="art-file-pager">
      <div class="art-file-pager-left">
        <slot name="pager-left" />
      </div>
      <!-- 与 ArtTable 的分页条同一套口径：条数 / 每页条数 / 页码 / 跳页，窄屏自动收窄 -->
      <el-pagination
        :size="isNarrow ? 'small' : 'default'"
        :current-page="page"
        :page-size="limit"
        :total="total"
        :page-sizes="pageSizes"
        :layout="pagerLayout"
        background
        @current-change="onCurrentChange"
        @size-change="onSizeChange"
      />
    </div>

    <!-- 右键菜单：与 ArtTable 同一套实现（贴边平移 + 点外部关闭） -->
    <Teleport to="body">
      <div v-if="menuVisible" ref="menuRef" class="art-file-menu" :style="menuStyle" @contextmenu.prevent>
        <ArtContextMenu :items="contextItems" @command="onMenuCommand" />
      </div>
    </Teleport>
  </div>
</template>

<script lang="ts">
/** 文件项：页面自己的行类型只要满足这几个字段就能传进来 */
export interface ArtFileItem {
  id: number | string
  name: string
  /** 可访问地址（图片缩略图、下载链接都从这里取） */
  url?: string
  /** 单独的缩略图地址（大图预览用 `url`） */
  thumb?: string
  /** 是否视频：为 true 时把 `thumb`（截帧封面）当缩略图并叠加播放角标 */
  is_video?: boolean
  /** 字节数 */
  size?: number
  /** 扩展名（不传则从 `name` 里取） */
  ext?: string
  /** 更新时间（已格式化好的字符串） */
  updatedAt?: string
  /** 原行数据，右键菜单回传时带上 */
  raw?: Record<string, unknown>
}

/**
 * 上传中的占位项（`uploads` 用）。
 *
 * 只传进度数据，不传文件也不发请求 —— 组件不碰上传逻辑，
 * 页面自己维护这个数组（上传开始 push、进度回调改 `percent`、结束 splice）。
 */
export interface ArtFileUpload {
  /** 唯一键（和条目的 `id` 不会冲突：渲染时加了 `upload-` 前缀） */
  uid: number | string
  name: string
  /** 0~100 */
  percent: number
  /** 到这个百分比就认为传输已完成、在等服务端处理，默认 99 */
  donePercent?: number
}
</script>

<script setup lang="ts">
/**
 * 文件列表视图（网格 / 列表两种形态，带右键菜单）。
 *
 * 与 `ArtTable` 的分工：表格擅长「字段多、要对齐、要筛选」的场景；
 * 附件更依赖缩略图和文件名，用表格看图片只能看到一串名字。
 * 所以这里给的是**展示层**，切换、排序、上传、删除全部由页面驱动。
 *
 * 交互约定：
 *  - 单击选中（配合 `selectable`），双击打开（`@open`）；
 *  - 右键菜单项由页面传（权限判断也在页面），组件只管定位与关闭；
 *  - 图片走 `el-image` 的预览，缩放/旋转是它自带的，不用另外引查看器。
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useEventListener, useMediaQuery } from '@vueuse/core'
import { useRoute } from 'vue-router'
import { clampToViewport } from '@/utils/placement'
import ArtContextMenu, { type ArtContextMenuItem } from './ArtContextMenu.vue'

const props = withDefaults(
  defineProps<{
    items: ArtFileItem[]
    /**
     * 正在上传的项：渲染在列表末尾的占位卡片（带进度）。
     *
     * 不传就是纯展示组件，老页面不受影响。
     */
    uploads?: ArtFileUpload[]
    /** 视图形态：网格 / 列表 */
    view?: 'grid' | 'list'
    loading?: boolean
    /** 显示勾选框（多选批量操作） */
    selectable?: boolean
    /** 已选中的 id（配合 `selectable`，支持 `v-model:selected`） */
    selected?: Array<number | string>
    /** 右键菜单项；为空数组时右键只保留浏览器默认菜单 */
    contextItems?: ArtContextMenuItem[]
    /** 是否显示分页条（默认关闭，分页数据由页面切片 / 接口提供） */
    pagination?: boolean
    /** 总条数（`pagination` 为 true 时生效，算页数用） */
    total?: number
    /** 可选的每页条数（与 ArtTable 同名同义） */
    pageSizes?: number[]
    /**
     * 点击缩略图是否打开大图预览。
     *
     * 默认开启（看素材的常规用法）；挑选模式（点头像即选用）要关掉：
     * 否则点缩略图只会弹预览遮罩，永远选不中。
     */
    preview?: boolean
    /** 空列表文案（不传则用通用「暂无数据」） */
    emptyText?: string
  }>(),
  {
    uploads: () => [],
    view: 'grid',
    loading: false,
    selectable: false,
    selected: () => [],
    contextItems: () => [],
    pagination: false,
    total: 0,
    pageSizes: () => [12, 24, 48, 96],
    preview: true,
    emptyText: '',
  },
)

const emit = defineEmits<{
  'update:selected': [ids: Array<number | string>]
  /** 双击打开 */
  open: [item: ArtFileItem]
  /** 单击选中（未开 `selectable` 时也会触发，页面可用来做「当前项」） */
  pick: [item: ArtFileItem]
  /** 右键菜单点击（`items` 的 key） */
  command: [key: string, item: ArtFileItem]
  /** 翻页（页面拿到即可按新页码重新切片 / 请求） */
  'page-change': [value: number]
  /** 换每页条数 */
  'size-change': [value: number]
}>()

/** 页码 / 每页条数：与 ArtTable 一样双向绑定，页面切片 / 请求都能直接复用 */
const page = defineModel<number>('page', { default: 1 })
const limit = defineModel<number>('limit', { default: 24 })

const { t } = useI18n({ useScope: 'global' })
const route = useRoute()

/** 窄屏（手机 / 分屏）收掉条数与跳页，避免分页条本身占满一行 */
const isNarrow = useMediaQuery('(max-width: 768px)')
const pagerLayout = computed(() => (isNarrow.value ? 'prev, pager, next' : 'total, sizes, prev, pager, next, jumper'))

function onCurrentChange(value: number): void {
  page.value = value
  emit('page-change', value)
}

function onSizeChange(value: number): void {
  limit.value = value
  emit('size-change', value)
}

const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg']

function extOf(item: ArtFileItem): string {
  if (item.ext) {
    return item.ext.replace(/^\./, '').toLowerCase()
  }
  const dot = item.name.lastIndexOf('.')
  return dot >= 0 ? item.name.slice(dot + 1).toLowerCase() : ''
}

function isImage(item: ArtFileItem): boolean {
  return IMAGE_EXT.includes(extOf(item)) && Boolean(item.url || item.thumb)
}

/**
 * 视频缩略图：有截帧封面才展示，没有就退回扩展名块。
 *
 * 不能拿视频 `url` 兜底 —— `<img>` 加载 mp4 只会得到裂图，比没封面更难看。
 */
function isVideoThumb(item: ArtFileItem): boolean {
  return Boolean(item.is_video) && Boolean(item.thumb)
}

/** 扩展名配色：扫一眼能分出文档 / 表格 / 压缩包，比统一灰字强 */
function extColor(item: ArtFileItem): string {
  const ext = extOf(item)
  if (['doc', 'docx', 'pdf', 'txt', 'md'].includes(ext)) {
    return 'var(--el-color-primary)'
  }
  if (['xls', 'xlsx', 'csv'].includes(ext)) {
    return 'var(--el-color-success)'
  }
  if (['zip', 'rar', '7z', 'gz', 'tar'].includes(ext)) {
    return 'var(--el-color-warning)'
  }
  return 'var(--art-sub)'
}

function formatSize(size?: number): string {
  if (!size || size <= 0) {
    return ''
  }
  const units = ['B', 'KB', 'MB', 'GB']
  let value = size
  let index = 0
  while (value >= 1024 && index < units.length - 1) {
    value /= 1024
    index += 1
  }
  return `${value >= 10 || index === 0 ? Math.round(value) : value.toFixed(1)}${units[index]}`
}

function subText(item: ArtFileItem): string {
  return [formatSize(item.size), item.updatedAt].filter(Boolean).join(' · ')
}

/**
 * 上传中占位项的副文案。
 *
 * 传输到 `donePercent` 后浏览器已经拿不到任何进度（后端在转码 / 入库），
 * 这时改说「处理中」，而不是让百分比停在 99% 让人以为卡住了。
 */
function uploadSubText(task: ArtFileUpload): string {
  return task.percent >= (task.donePercent ?? 99)
    ? t('core.common.upload.processing')
    : t('core.common.upload.uploading')
}

const imageList = computed(() => props.items.filter((item) => isImage(item)).map((item) => item.url || item.thumb))

function imageIndex(item: ArtFileItem): number {
  return Math.max(0, imageList.value.indexOf(item.url || item.thumb))
}

const selectedSet = computed(() => new Set(props.selected))

function isSelected(item: ArtFileItem): boolean {
  return selectedSet.value.has(item.id)
}

function toggle(item: ArtFileItem): void {
  const next = props.selected.filter((id) => id !== item.id)
  if (!selectedSet.value.has(item.id)) {
    next.push(item.id)
  }
  emit('update:selected', next)
}

function onClick(item: ArtFileItem): void {
  if (props.selectable) {
    toggle(item)
  }
  emit('pick', item)
}

/**
 * 缩略图点击。
 *
 * - 勾选模式（`selectable`）：**整块可点** —— 点图就等于点那一格，直接切换勾选，
 *   同时关掉图片预览（否则点一下弹大图、还以为没选上）。缩略图占满了一格，
 *   只让用户点左上角那个小方框才能勾上，批量删几十张图时会点到手酸。
 * - 其余情况：预览开着时拦住冒泡（别顺手把条目也选中了）；
 *   预览关掉时（挑选模式）放行，让点击冒泡到整卡片的 `pick`。
 */
function onThumbClick(event: MouseEvent, item: ArtFileItem): void {
  if (props.selectable) {
    event.stopPropagation()
    toggle(item)

    return
  }

  if (props.preview) {
    event.stopPropagation()
  }
}

/* ---- 右键菜单 ---- */
const menuVisible = ref(false)
const menuRef = ref<HTMLElement | null>(null)
const menuStyle = ref<Record<string, string>>({})
const menuItem = ref<ArtFileItem | null>(null)
let point = { x: 0, y: 0 }

function openMenu(event: MouseEvent, item: ArtFileItem): void {
  if (props.contextItems.length === 0) {
    return
  }
  menuItem.value = item
  point = { x: event.clientX, y: event.clientY }
  menuStyle.value = { left: `${event.clientX}px`, top: `${event.clientY}px` }
  menuVisible.value = true
  void Promise.resolve().then(placeMenu)
}

function placeMenu(): void {
  const el = menuRef.value
  if (!el) {
    return
  }
  const placed = clampToViewport(point, el.getBoundingClientRect(), {
    width: window.innerWidth,
    height: window.innerHeight,
  })
  menuStyle.value = { left: `${placed.x}px`, top: `${placed.y}px` }
}

function closeMenu(): void {
  menuVisible.value = false
}

function onMenuCommand(key: string): void {
  const item = menuItem.value
  closeMenu()
  if (item) {
    emit('command', key, item)
  }
}

function onDocumentClick(): void {
  if (menuVisible.value) {
    closeMenu()
  }
}

useEventListener(document, 'click', onDocumentClick)
useEventListener(document, 'keydown', (event: KeyboardEvent) => {
  if (menuVisible.value && event.key === 'Escape') {
    closeMenu()
  }
})
useEventListener(window, 'scroll', closeMenu, { capture: true, passive: true })
watch(() => route.fullPath, closeMenu)
</script>

<style scoped>
.art-file-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-height: 0;
}

.art-file-loading {
  min-height: 160px;
}

/* 分页：与 ArtTable 的分页条同一套排布（左侧留页面自定义区，右侧分页器） */
.art-file-pager {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  padding-top: 12px;
}

.art-file-pager-left {
  font-size: 13px;
  color: var(--art-sub);
}

.art-file-items {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(148px, 1fr));
  gap: 10px;
  overflow-y: auto;
}

.is-list .art-file-items {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.art-file-item {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 8px;
  cursor: default;
  border: 1px solid var(--art-card-border);
  border-radius: 8px;
}

.is-list .art-file-item {
  flex-direction: row;
  gap: 10px;
  align-items: center;
  padding: 6px 10px;
}

.art-file-item:hover {
  border-color: var(--el-color-primary-light-5);
}

.art-file-item.is-checked {
  background: var(--el-color-primary-light-9);
  border-color: var(--el-color-primary-light-3);
}

/* 上传中的占位卡片：虚线边框 + 主色浅底，一眼区分「还没传完」 */
.art-file-item.is-uploading {
  background: var(--el-color-primary-light-9);
  border-style: dashed;
  border-color: var(--el-color-primary-light-5);
}

.art-file-thumb.is-uploading {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-8);
}

.art-file-upload-percent {
  font-size: 15px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.is-list .art-file-upload-percent {
  font-size: 11px;
}

/* 进度条压在缩略图下沿：换行内容不会跳动，宽度跟着数字走 */
.art-file-upload-bar {
  position: absolute;
  bottom: 0;
  left: 0;
  height: 3px;
  background: var(--el-color-primary);
  border-radius: 0 2px 2px 0;
  transition: width 0.2s ease;
}

.art-file-check {
  position: absolute;
  top: 4px;
  left: 6px;
  z-index: 1;
  padding: 0 2px;
  background: var(--el-bg-color-overlay);
  border-radius: 4px;
}

/*
 * 缩略图底色：透明 PNG / 白色 logo 直接贴在卡片白底上会「看不见边界」，
 * 看起来像图片没加载出来。给一层中性底（暗色下自动变深），
 * `fit="cover"` 时也顺便把非图片比例的留白填住。
 */
.art-file-thumb {
  width: 100%;
  height: 88px;
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

.is-list .art-file-thumb {
  flex: 0 0 auto;
  width: 36px;
  height: 36px;
}

.art-file-thumb.is-ext {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  font-weight: 600;
  text-transform: uppercase;
  background: var(--el-fill-color-light);
}

/* 视频封面：包一层才能把播放角标压在图上 */
.art-file-thumb-wrap {
  position: relative;
  width: 100%;
}

.art-file-thumb-wrap .art-file-thumb {
  display: block;
}

.is-list .art-file-thumb-wrap {
  flex: 0 0 auto;
  width: 36px;
  height: 36px;
}

.art-file-play {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22px;
  color: #fff;
  background: rgb(0 0 0 / 28%);
  border-radius: 6px;
  pointer-events: none;
}

.is-list .art-file-play {
  font-size: 13px;
}

/* 标题 + 操作按钮：网格模式下按钮单独一行贴右，列表模式下与标题同一行 */
.art-file-foot {
  display: flex;
  flex: 1 1 auto;
  gap: 8px;
  align-items: center;
  min-width: 0;
}

.is-grid .art-file-foot {
  flex-direction: column;
  align-items: stretch;
  gap: 2px;
}

.art-file-meta {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.art-file-name {
  overflow: hidden;
  font-size: 12px;
  color: var(--el-text-color-regular);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.is-list .art-file-name {
  font-size: 13px;
}

.art-file-sub {
  font-size: 11px;
  color: var(--art-muted);
}

/* 操作区：跟在标题下方，网格里靠右；一行最多 3 个图标按钮也不挤 */
.art-file-actions {
  display: flex;
  flex: 0 0 auto;
  gap: 2px;
  align-items: center;
  margin-left: auto;
}

.is-grid .art-file-actions {
  justify-content: flex-end;
}

/* 页面按权限把按钮全藏起来时不占位（否则会多出一行空白） */
.art-file-actions:empty {
  display: none;
}

/* 相邻按钮的默认 12px 外边距和上面的 gap 叠加会显得松散，这里统一交给 gap */
.art-file-actions :deep(.el-button + .el-button) {
  margin-left: 0;
}

.art-file-actions :deep(.el-button) {
  padding: 0 2px;
}

.art-file-menu {
  position: fixed;
  z-index: 3000;
  padding: 4px 0;
  background: var(--el-bg-color-overlay);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  box-shadow: var(--el-box-shadow-light);
}
</style>
