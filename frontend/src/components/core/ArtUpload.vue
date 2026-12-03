<template>
  <div class="art-upload" :class="[`is-${listType}`, { 'is-disabled': disabled }]">
    <!-- 选择区：picture 模式是一个大方块，text 模式是一条按钮 + 提示 -->
    <div
      v-if="listType === 'picture'"
      class="art-upload-zone"
      :class="{ 'is-dragover': dragover }"
      @click="pick"
      @dragover.prevent="onDragOver"
      @dragleave.prevent="dragover = false"
      @drop.prevent="onDrop"
    >
      <el-icon :size="22"><ArtIcon name="icon-plus" /></el-icon>
      <span v-if="rest > 0" class="art-upload-zone-tip">{{ t('core.common.upload.pick') }}</span>
      <span v-if="rest > 0" class="art-upload-zone-count">{{ displayItems.length }}/{{ limit }}</span>
    </div>
    <div v-else class="art-upload-bar">
      <el-button :disabled="disabled || rest <= 0" @click="pick">
        <el-icon><ArtIcon name="icon-upload-filled" /></el-icon>
        <span>{{ t('core.common.upload.pick') }}</span>
      </el-button>
      <span class="art-upload-hint">{{ tip || t('core.common.upload.dragTip') }}</span>
    </div>

    <input ref="inputRef" type="file" class="art-upload-input" :multiple="multiple" :accept="accept" @change="onPick" />

    <!-- 列表：已完成项（来自 v-model）+ 待上传/上传中/失败项（内部队列） -->
    <div v-if="displayItems.length" class="art-upload-list">
      <div
        v-for="(item, index) in displayItems"
        :key="item.uid"
        class="art-upload-item"
        :class="{ 'is-error': item.status === 'error' }"
        :draggable="sortable && allDone && !disabled"
        @dragstart="onItemDragStart(index)"
        @dragover.prevent
        @drop.prevent="onItemDrop(index)"
      >
        <el-image
          v-if="listType === 'picture' && item.url"
          :src="item.url"
          fit="cover"
          class="art-upload-thumb"
          :preview-src-list="previewList"
          :initial-index="previewIndex(item)"
          preview-teleported
        />
        <el-icon v-else-if="listType === 'picture'" class="art-upload-thumb is-file" :size="18">
          <ArtIcon name="icon-file" />
        </el-icon>

        <div class="art-upload-meta">
          <span class="art-upload-name" :title="item.name">{{ item.name }}</span>
          <div v-if="item.status === 'uploading'" class="art-upload-progress">
            <el-progress :percentage="item.percent" :show-text="false" :stroke-width="4" />
            <span class="art-upload-percent">{{ item.percent }}%</span>
          </div>
          <span v-else-if="item.status === 'error'" class="art-upload-state">
            {{ errorText(item) }}
          </span>
        </div>

        <div class="art-upload-actions">
          <el-button v-if="item.status === 'error'" link type="primary" size="small" @click="retry(item)">
            {{ t('core.common.upload.retry') }}
          </el-button>
          <el-button
            :disabled="disabled && item.status !== 'ready'"
            link
            type="danger"
            size="small"
            @click="removeItem(item)"
          >
            {{ t('core.common.upload.remove') }}
          </el-button>
        </div>
      </div>
    </div>

    <div v-if="!autoUpload && pendingCount > 0" class="art-upload-footer">
      <el-button type="primary" size="small" :loading="uploading" @click="submit">
        {{ t('core.common.upload.start') }}（{{ pendingCount }}）
      </el-button>
    </div>
  </div>
</template>

<script lang="ts">
/** 一个上传项：已完成项由 `v-model` 持有，队列项由组件内部维护 */
export interface ArtUploadItem {
  /** 唯一键（拖动排序、列表 key 用） */
  uid: string
  name: string
  /** 可访问地址（上传成功后由 `upload` 回调返回） */
  url: string
  /** `done` 的是 v-model 里的项，其余只可能出现在内部队列 */
  status: 'ready' | 'uploading' | 'done' | 'error'
  /** 0~100 */
  percent: number
  /** 字节数 */
  size?: number
  /** 上传失败的原因（展示用） */
  message?: string
  /** 上传接口返回的原始数据（业务 id、路径等） */
  detail?: unknown
}
</script>

<script setup lang="ts">
/**
 * 上传（文件 / 图片墙）。
 *
 * **不绑定任何后端**：分片、秒传、直传 OSS 各家不同，组件只要求一个回调
 * `upload(file, onProgress) => Promise<ArtUploadItem>`，由页面决定怎么传。
 * 这样「素材附件走文件库分片上传」「头像走直传」能共用同一套交互。
 *
 * 三个固定行为（都是踩过的坑）：
 *  1. **默认手动提交**：选完文件先攒着，点「开始上传」才真传 —— 用户选错文件时
 *     不会白传一遍几十 MB（`autoUpload` 可开）；
 *  2. **上限/大小在入口拦**：超限文件直接跳过并提示，而不是传完再报错；
 *  3. **失败可单条重试**：整批失败让用户重选一遍，体验最差。
 *
 * 图片墙的拖动排序只在「全部已完成」时启用：队列里有正在传的项时排序没有意义，
 * 而且拖动会让进度条位置错乱。
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import ArtIcon from './ArtIcon.vue'

const props = withDefaults(
  defineProps<{
    /** 已上传完成的项 */
    modelValue?: ArtUploadItem[]
    /**
     * 上传实现：拿到 `File` 和进度回调，返回完成后的项。
     *
     * 抛错即视为失败（组件展示 error 态并提供重试）。
     */
    upload: (file: File, onProgress: (percent: number) => void) => Promise<ArtUploadItem>
    /** 列表形态：`text` 一行一条，`picture` 九宫格 */
    listType?: 'text' | 'picture'
    multiple?: boolean
    /** 最多几个文件 */
    limit?: number
    /** 单文件大小上限（MB） */
    maxSize?: number
    /** `accept` 属性，如 `image/*`、`.pdf,.docx` */
    accept?: string
    /** 选完立即上传（默认关：攒着等「开始上传」） */
    autoUpload?: boolean
    /** 图片墙允许拖动排序（仅当全部完成时生效） */
    sortable?: boolean
    disabled?: boolean
    /** 选择区的提示文案（不传用默认） */
    tip?: string
  }>(),
  {
    modelValue: () => [],
    listType: 'text',
    multiple: true,
    limit: 9,
    maxSize: 50,
    accept: '',
    autoUpload: false,
    sortable: true,
    disabled: false,
    tip: '',
  },
)

const emit = defineEmits<{
  'update:modelValue': [items: ArtUploadItem[]]
  /** 单个文件上传成功 */
  success: [item: ArtUploadItem]
  /** 单个文件上传失败 */
  error: [item: ArtUploadItem]
  /** 全部队列跑完（批量场景收尾用） */
  finish: []
}>()

const { t } = useI18n({ useScope: 'global' })

const inputRef = ref<HTMLInputElement | null>(null)
const dragover = ref(false)
/** 待上传 / 上传中 / 失败的项 */
const queue = ref<ArtUploadItem[]>([])
const uploading = ref(false)

let seq = 0
function nextUid(): string {
  seq += 1
  return `up-${Date.now().toString(36)}-${seq}`
}

const displayItems = computed<ArtUploadItem[]>(() => [...props.modelValue, ...queue.value])
const pendingCount = computed(() => queue.value.filter((item) => item.status === 'ready').length)
const allDone = computed(() => queue.value.length === 0)
const rest = computed(() => Math.max(0, props.limit - displayItems.value.length))
const previewList = computed(() => props.modelValue.filter((item) => item.url).map((item) => item.url))

function previewIndex(item: ArtUploadItem): number {
  return Math.max(0, previewList.value.indexOf(item.url))
}

function errorText(item: ArtUploadItem): string {
  return item.message || t('core.common.upload.failed')
}

function pick(): void {
  if (props.disabled || rest.value <= 0) {
    return
  }
  inputRef.value?.click()
}

function onDragOver(): void {
  if (!props.disabled) {
    dragover.value = true
  }
}

function onDrop(event: DragEvent): void {
  dragover.value = false
  if (props.disabled) {
    return
  }
  addFiles(Array.from(event.dataTransfer?.files ?? []))
}

function onPick(event: Event): void {
  const input = event.target as HTMLInputElement
  addFiles(Array.from(input.files ?? []))
  // 清空 value：否则连续选同一个文件不会再触发 change
  input.value = ''
}

/** 入口校验：数量、大小。超出的直接跳过并提示，不进入队列 */
function addFiles(files: File[]): void {
  const accepted: File[] = []
  for (const file of files) {
    if (displayItems.value.length + accepted.length >= props.limit) {
      ElMessage.warning(t('core.common.upload.limit', { count: props.limit }))
      break
    }
    if (file.size > props.maxSize * 1024 * 1024) {
      ElMessage.warning(t('core.common.upload.tooLarge', { name: file.name, size: props.maxSize }))
      continue
    }
    accepted.push(file)
    if (!props.multiple) {
      break
    }
  }

  const items = accepted.map<ArtUploadItem>((file) => ({
    uid: nextUid(),
    name: file.name,
    url: '',
    status: 'ready',
    percent: 0,
    size: file.size,
    detail: file,
  }))
  if (items.length === 0) {
    return
  }
  queue.value = [...queue.value, ...items]
  if (props.autoUpload) {
    void startItems(items)
  }
}

/**
 * 逐条上传（并发 1）。
 *
 * 串行是刻意的：批量选 9 张图时并发上传会把弱网下的连接占满，
 * 进度条全部卡在 10% 比一条一条走更让人焦虑。
 */
async function startItems(items: ArtUploadItem[]): Promise<void> {
  uploading.value = true
  try {
    for (const item of items) {
      const file = item.detail as File | undefined
      if (!file) {
        continue
      }
      item.status = 'uploading'
      item.percent = 0
      item.message = ''
      try {
        const result = await props.upload(file, (percent) => {
          item.percent = Math.min(100, Math.max(0, Math.round(percent)))
        })
        // 用回调返回的项替换队列项：url / 业务 id 都由页面给
        const done: ArtUploadItem = { ...result, uid: item.uid, status: 'done', percent: 100 }
        queue.value = queue.value.filter((row) => row.uid !== item.uid)
        emit('update:modelValue', [...props.modelValue, done])
        emit('success', done)
      } catch (error) {
        item.status = 'error'
        item.message = error instanceof Error ? error.message : ''
        emit('error', item)
      }
    }
  } finally {
    uploading.value = false
    if (queue.value.every((item) => item.status !== 'ready')) {
      emit('finish')
    }
  }
}

/** 开始上传队列里所有 `ready` 的项 */
async function submit(): Promise<void> {
  const ready = queue.value.filter((item) => item.status === 'ready')
  if (ready.length === 0 || uploading.value) {
    return
  }
  await startItems(ready)
}

function retry(item: ArtUploadItem): void {
  if (uploading.value) {
    return
  }
  void startItems([item])
}

function removeItem(item: ArtUploadItem): void {
  // 上传中的不让删：请求已经发出去了，删掉反而留下一个后端看不见的孤儿文件
  if (item.status === 'uploading') {
    return
  }
  if (props.modelValue.some((row) => row.uid === item.uid)) {
    emit(
      'update:modelValue',
      props.modelValue.filter((row) => row.uid !== item.uid),
    )
    return
  }
  queue.value = queue.value.filter((row) => row.uid !== item.uid)
}

/* ---- 图片墙拖动排序（只在全部完成时启用） ---- */
let dragIndex = -1

function onItemDragStart(index: number): void {
  dragIndex = index
}

function onItemDrop(index: number): void {
  if (dragIndex < 0 || dragIndex === index || !allDone.value || !props.sortable) {
    dragIndex = -1
    return
  }
  const items = [...props.modelValue]
  const [moved] = items.splice(dragIndex, 1)
  items.splice(index, 0, moved)
  emit('update:modelValue', items)
  dragIndex = -1
}

defineExpose({ submit, pick })
</script>

<style scoped>
.art-upload {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.art-upload-input {
  display: none;
}

.art-upload-bar {
  display: flex;
  gap: 10px;
  align-items: center;
}

.art-upload-hint {
  font-size: 12px;
  color: var(--art-muted);
}

.art-upload-zone {
  display: flex;
  flex-direction: column;
  gap: 2px;
  align-items: center;
  justify-content: center;
  width: 84px;
  height: 84px;
  color: var(--art-sub);
  cursor: pointer;
  border: 1px dashed var(--art-card-border);
  border-radius: 8px;
}

.art-upload-zone:hover,
.art-upload-zone.is-dragover {
  color: var(--el-color-primary);
  border-color: var(--el-color-primary);
}

.art-upload-zone-tip {
  font-size: 12px;
}

.art-upload-zone-count {
  font-size: 11px;
  color: var(--art-muted);
}

.art-upload-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.is-picture .art-upload-list {
  display: grid;
  grid-template-columns: repeat(auto-fill, 84px);
  gap: 8px;
}

.art-upload-item {
  display: flex;
  gap: 8px;
  align-items: center;
  min-width: 0;
  padding: 4px 8px;
  background: var(--el-fill-color-lighter);
  border-radius: 6px;
}

.is-picture .art-upload-item {
  flex-direction: column;
  gap: 4px;
  padding: 0;
  background: transparent;
}

.is-picture .art-upload-item[draggable='true'] {
  cursor: grab;
}

.art-upload-item.is-error {
  background: var(--el-color-danger-light-9);
}

.art-upload-thumb {
  flex: 0 0 auto;
  width: 72px;
  height: 72px;
  border-radius: 6px;
}

.art-upload-thumb.is-file {
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--art-sub);
  background: var(--el-fill-color-light);
}

.art-upload-meta {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.is-picture .art-upload-meta {
  width: 72px;
}

.art-upload-name {
  overflow: hidden;
  font-size: 12px;
  color: var(--el-text-color-regular);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.art-upload-progress {
  display: flex;
  gap: 6px;
  align-items: center;
}

.art-upload-progress :deep(.el-progress) {
  flex: 1;
}

.art-upload-percent {
  font-size: 11px;
  color: var(--art-muted);
}

.art-upload-state {
  font-size: 11px;
  color: var(--el-color-danger);
}

.art-upload-actions {
  display: flex;
  flex: 0 0 auto;
  flex-direction: column;
  gap: 0;
}

.is-picture .art-upload-actions {
  flex-direction: row;
}

.art-upload-footer {
  display: flex;
}
</style>
