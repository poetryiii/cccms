<template>
  <div class="art-fill">
    <ArtSplitView aside-width="248px">
      <template #aside>
        <ArtTreePanel
          :title="t('cccms.file.categoryTreeTitle')"
          :data="treeData"
          :current-key="currentId"
          @node-click="onNodeClick"
        >
          <template #header>
            <el-tooltip :content="t('cccms.file.addTopCategory')" placement="top">
              <el-button v-auth="'cccms:file:category_save'" text circle @click="openCategoryCreate(0)"
                ><i class="ri-add-line"
              /></el-button>
            </el-tooltip>
            <!-- 只显示附件模块的分类，避免看到字典模块的分类 -->
            <RecycleToggle
              :active="categoryRecycle"
              :label="t('cccms.file.categoryTreeTitle')"
              @toggle="toggleCategoryRecycle"
            />
          </template>

          <template #node="{ data }">
            <span class="cat-node">
              <span class="cat-node-label">{{ data.name }}</span>
              <span v-if="data.id > 0" class="cat-node-actions">
                <!-- 分类回收站：节点操作换成还原 / 彻底删除 -->
                <template v-if="categoryRecycle">
                  <el-icon :title="t('core.table.restore')" @click.stop="onCategoryRestore(data)"
                    ><i class="ri-restart-line"
                  /></el-icon>
                  <el-icon :title="t('core.table.forceDelete')" @click.stop="onCategoryForceDelete(data)">
                    <i class="ri-delete-bin-line" />
                  </el-icon>
                </template>
                <template v-else>
                  <el-icon :title="t('cccms.file.addSubCategory')" @click.stop="openCategoryCreate(data.id)"
                    ><i class="ri-add-line"
                  /></el-icon>
                  <el-icon :title="t('cccms.file.renameCategory')" @click.stop="openCategoryEdit(data)"
                    ><i class="ri-edit-line"
                  /></el-icon>
                  <el-icon :title="t('core.common.delete')" @click.stop="onCategoryDelete(data)"
                    ><i class="ri-delete-bin-line"
                  /></el-icon>
                </template>
              </span>
            </span>
          </template>
        </ArtTreePanel>
      </template>

      <ArtTable
        v-if="view === 'table'"
        :columns="columns"
        :data="list"
        :loading="loading"
        :total="total"
        :recycle="recycle"
        selection
        selection-summary
        v-model:page="page"
        v-model:limit="limit"
        @refresh="load"
        @page-change="onPageChange"
        @size-change="onLimitChange"
        @selection-change="onSelectionChange"
        @restore="onRestore"
        @force-delete="onForceDelete"
      >
        <template #toolbar-right>
          <!-- 视图切换放右侧：回收站模式下 ArtTable 也会渲染这个插槽，切回表格不会被困住 -->
          <el-segmented :model-value="view" :options="viewOptions" size="small" @update:model-value="onViewChange" />
          <RecycleToggle :active="recycle" :label="t('cccms.file.recycleLabel')" @toggle="toggle" />
        </template>

        <template #toolbar>
          <FileToolbar
            :selection-count="selection.length"
            :current-id="currentId"
            :current-node-name="currentNodeName"
            :recycle="recycle"
            @upload="uploadVisible = true"
            @move="openMove"
            @clear="clearNode"
          />
        </template>

        <!--
          is_image 由后台 upload.image_ext 配置推导；is_video + cover_url 由视频截帧得到。
          私有附件不走直链，显示锁图标（封面同样是直链，私有的一律 403，别指望能显示）。
        -->
        <template #preview="{ row }">
          <el-image
            v-if="row.is_image && row.is_public === 1"
            class="file-thumb"
            :src="row.thumb_url || row.url"
            :preview-src-list="[row.url]"
            preview-teleported
            fit="cover"
          />
          <span v-else-if="row.is_video && row.cover_url && row.is_public === 1" class="file-thumb-video">
            <el-image class="file-thumb" :src="row.cover_url" fit="cover" />
            <el-icon class="file-thumb-play"><i class="ri-play-fill" /></el-icon>
          </span>
          <el-icon v-else-if="row.is_public !== 1" :size="18" class="file-thumb-icon">
            <i class="ri-lock-line" />
          </el-icon>
          <el-icon v-else :size="18" class="file-thumb-icon"><i class="ri-file-text-line" /></el-icon>
        </template>

        <template #public="{ row }">
          <el-tooltip :content="t('cccms.file.publicTip')" placement="top">
            <el-switch
              :model-value="row.is_public === 1"
              :disabled="!userStore.hasAuth('cccms:file:public')"
              :before-change="() => onTogglePublic(row)"
            />
          </el-tooltip>
        </template>

        <template #ext="{ row }">
          <el-tag effect="plain" size="small">{{ row.ext }}</el-tag>
        </template>

        <template #size="{ row }">
          {{ formatBytes(row.size) }}
        </template>

        <template #action="{ row }">
          <!-- PDF 走内置对话框预览，其余类型回退到新窗口打开（浏览器自行决定预览或下载） -->
          <el-button link type="primary" @click="openPreview(row)">
            {{ row.is_pdf ? t('cccms.file.preview') : t('cccms.file.view') }}
          </el-button>
          <el-button link type="primary" @click="downloadAttachment(row)">{{ t('cccms.file.download') }}</el-button>
          <el-popconfirm :title="t('cccms.file.deleteConfirm')" @confirm="onDelete(row.id)">
            <template #reference>
              <el-button v-auth="'cccms:file:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
            </template>
          </el-popconfirm>
        </template>

        <!--
          行右键菜单：和操作列同一个动作集，只是把「要先把鼠标移到最右边那列」省掉。
          回收站模式下不提供删除（回收站里的删除语义是「彻底删除」，走工具栏统一入口更稳）。
        -->
        <template #context-menu="{ row }">
          <ArtContextMenu :items="contextMenuItems(row)" @command="onContextCommand($event, row)" />
        </template>
      </ArtTable>

      <!--
        缩略图视图：附件主要是看「长什么样」，表格只能看到名字。
        与表格共用 useTable 的 list / page / limit / total 与勾选集合，切换不重新请求。
      -->
      <div v-else class="file-grid">
        <div class="file-grid-toolbar">
          <FileToolbar
            :selection-count="selection.length"
            :current-id="currentId"
            :current-node-name="currentNodeName"
            :recycle="recycle"
            @upload="uploadVisible = true"
            @move="openMove"
            @clear="clearNode"
            @restore="onRestore"
            @force-delete="onForceDelete"
          />
          <!-- 回收站开关也要在这里有一份：网格视图没有 ArtTable 的工具栏右侧插槽 -->
          <RecycleToggle
            class="recycle-toggle"
            :active="recycle"
            :label="t('cccms.file.recycleLabel')"
            @toggle="toggle"
          />
          <el-segmented
            class="view-switch"
            :model-value="view"
            :options="viewOptions"
            size="small"
            @update:model-value="onViewChange"
          />
        </div>

        <ArtFileList
          :items="fileItems"
          :loading="loading"
          selectable
          :selected="selectedIds"
          :context-items="gridContextItems"
          class="file-grid-body"
          @update:selected="onGridSelection"
          @open="onGridOpen"
          @command="onGridCommand"
        >
          <!-- 回收站：网格里没有操作列，单条的「还原 / 彻底删除」放这里 -->
          <template #actions="{ item }">
            <template v-if="recycle">
              <el-button v-auth="auth.restore" link type="primary" size="small" @click.stop="onRestore(asRow(item))">{{
                t('core.table.restore')
              }}</el-button>
              <el-button
                v-auth="auth.forceDelete"
                link
                type="danger"
                size="small"
                @click.stop="onForceDelete(asRow(item))"
                >{{ t('core.table.forceDelete') }}</el-button
              >
            </template>
          </template>
        </ArtFileList>

        <el-pagination
          class="file-grid-pager"
          background
          layout="total, sizes, prev, pager, next"
          :current-page="page"
          :page-size="limit"
          :page-sizes="[10, 15, 30, 50, 100]"
          :total="total"
          @current-change="onPageChange"
          @size-change="onLimitChange"
        />
      </div>
    </ArtSplitView>

    <!-- 分类表单 -->
    <el-dialog
      destroy-on-close
      v-model="categoryVisible"
      :title="categoryForm.id ? t('cccms.file.editCategoryTitle') : t('cccms.file.createCategoryTitle')"
      :close-on-click-modal="false"
    >
      <el-form ref="categoryFormRef" :model="categoryForm" :rules="categoryRules" :label-width="FORM_LABEL_WIDTH.BASE">
        <el-form-item :label="t('cccms.file.parentCategoryLabel')" prop="parent_id">
          <el-tree-select
            v-model="categoryForm.parent_id"
            :data="categoryOptions"
            :props="{ label: 'name', children: 'children' }"
            node-key="id"
            check-strictly
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item :label="t('cccms.file.categoryNameLabel')" prop="name">
          <el-input v-model="categoryForm.name" :placeholder="t('cccms.file.categoryNamePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.file.sortLabel')" prop="sort">
          <el-input-number v-model="categoryForm.sort" :min="0" />
        </el-form-item>
        <el-form-item :label="t('cccms.file.remarkLabel')" prop="remark">
          <el-input v-model="categoryForm.remark" :placeholder="t('cccms.file.remarkPlaceholder')" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="categoryVisible = false">{{ t('core.common.cancel') }}</el-button>
        <el-button type="primary" :loading="saving" @click="submitCategory">{{ t('core.common.confirm') }}</el-button>
      </template>
    </el-dialog>

    <!-- 移动到分类 -->
    <el-dialog v-model="moveVisible" :title="t('cccms.file.moveTitle')" destroy-on-close>
      <el-form :label-width="FORM_LABEL_WIDTH.BASE">
        <el-form-item :label="t('cccms.file.targetCategoryLabel')">
          <el-tree-select
            v-model="moveTarget"
            :data="moveOptions"
            :props="{ label: 'name', children: 'children' }"
            node-key="id"
            check-strictly
            style="width: 100%"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="moveVisible = false">{{ t('core.common.cancel') }}</el-button>
        <el-button type="primary" :loading="saving" @click="submitMove">{{ t('core.common.confirm') }}</el-button>
      </template>
    </el-dialog>

    <!-- PDF 在线预览：内嵌浏览器自带阅读器；destroy-on-close 保证关闭后不再加载 -->
    <el-dialog
      v-model="previewVisible"
      :title="previewTitle"
      top="5vh"
      class="pdf-preview-dialog"
      destroy-on-close
      @closed="onPreviewClosed"
    >
      <iframe v-if="previewUrl" :src="previewUrl" class="pdf-frame" :title="t('cccms.file.pdfPreview')" />
      <template #footer>
        <el-button @click="openUrl(previewUrl)">{{ t('cccms.file.openInNewWindow') }}</el-button>
        <el-button @click="previewVisible = false">{{ t('cccms.file.close') }}</el-button>
      </template>
    </el-dialog>

    <!--
      上传：选完先攒着，点「开始上传」才真传（`ArtUpload` 默认手动提交）。
      分成「小文件单请求 / 大文件分片」仍是按体积自动分流，用户只有一个入口。
    -->
    <el-dialog
      v-model="uploadVisible"
      :title="t('cccms.file.upload')"
      :close-on-click-modal="false"
      :before-close="guardUploadClose"
    >
      <ArtUpload
        v-model="uploadItems"
        :upload="uploadFile"
        :limit="20"
        :max-size="2048"
        :disabled="uploading"
        :tip="t('cccms.file.uploadTip')"
        @finish="onUploadFinish"
      />
      <template #footer>
        <el-button @click="closeUpload">{{ t('cccms.file.close') }}</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:file' })

import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { useStorage } from '@vueuse/core'
import ArtSplitView from '@/components/core/ArtSplitView.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import ArtFileList, { type ArtFileItem } from '@/components/core/ArtFileList.vue'
import FileToolbar from './modules/FileToolbar.vue'
import ArtUpload, { type ArtUploadItem } from '@/components/core/ArtUpload.vue'
import ArtContextMenu, { type ArtContextMenuItem } from '@/components/core/ArtContextMenu.vue'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import ArtTreePanel from '@/components/core/ArtTreePanel.vue'
import { confirmDanger } from '@/utils/confirm'
import { copyText } from '@/utils/clipboard'
import { useTable } from '@/composables/useTable'
import { formatBytes } from '@/utils/format'
import { useRecycle } from '@/composables/useRecycle'
import { useCategoryTree } from '@/composables/useCategoryTree'
import { useUserStore } from '@/stores/user'
import {
  fileBlobUrl,
  fileDelete,
  fileList,
  fileMove,
  fileSetPublic,
  fileUpload,
  fileUploadChunk,
  fileUploadComplete,
  fileUploadInit,
  type FileRow,
} from '@/api/file'
import { downloadFile } from '@/api/request'
import type { ArtTableColumn } from '@/types/table'
import { FORM_LABEL_WIDTH } from '@/utils/form'

const MODULE = 'file' as const

interface Query {
  original_name: string
  ext: string
  /** 上传时间范围（列头日期筛选写入） */
  start: string
  end: string
}

const MAX_SIZE = 10 * 1024 * 1024
/** 超过该体积就不算 SHA-1 秒传指纹（整文件读进内存哈希，再大无谓） */
const HASH_LIMIT = 64 * 1024 * 1024
/** 分片大小：与后端 ChunkUpload::CHUNK_SIZE 一致 */
const CHUNK_SIZE = 4 * 1024 * 1024

const { t } = useI18n({ useScope: 'global' })
const userStore = useUserStore()

// 表格列文案跟随语言切换，用 computed 包裹
const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'id', label: 'ID', width: 76 },
  { prop: 'preview', label: t('cccms.file.preview'), width: 76, align: 'center', slot: 'preview' },
  {
    prop: 'original_name',
    label: t('cccms.file.nameLabel'),
    minWidth: 200,
    filter: { type: 'text', placeholder: t('cccms.file.searchPlaceholder') },
  },
  { prop: 'category_name', label: t('cccms.file.categoryColumnLabel'), width: 140 },
  {
    prop: 'ext',
    label: t('cccms.file.typeLabel'),
    width: 100,
    align: 'center',
    slot: 'ext',
    filter: { type: 'text', placeholder: t('cccms.file.extPlaceholder') },
  },
  { prop: 'size', label: t('cccms.file.sizeLabel'), width: 110, align: 'right', slot: 'size', sortable: 'custom' },
  { prop: 'is_public', label: t('cccms.file.publicLabel'), width: 90, align: 'center', slot: 'public' },
  {
    prop: 'create_time',
    label: t('cccms.file.uploadTimeLabel'),
    width: 170,
    filter: { type: 'date' },
    sortable: 'custom',
  },
  // 操作列：预览 / 下载 / 删除，中文约 132px
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 140,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
  },
])

/* ---- 视图形态（表格 / 缩略图）：记住上次选择，切换不重新请求 ---- */
type FileView = 'table' | 'grid'
const view = useStorage<FileView>('cccms_file_view', 'table')
const viewOptions = computed(() => [
  { label: t('cccms.file.viewTable'), value: 'table' },
  { label: t('cccms.file.viewGrid'), value: 'grid' },
])

/** `el-segmented` 的值是 `string | number | boolean`，收窄回视图类型 */
function onViewChange(value: string | number | boolean): void {
  view.value = value === 'grid' ? 'grid' : 'table'
}

/* ---- 左侧分类树 ---- */
const {
  saving,
  currentId,
  categoryRecycle,
  toggleCategoryRecycle,
  onCategoryRestore,
  onCategoryForceDelete,
  treeData,
  currentNodeName,
  categoryOptions,
  selectorOptions: moveOptions,
  loadCategories,
  onNodeClick,
  clearNode,
  categoryFormRef,
  categoryVisible,
  categoryForm,
  categoryRules,
  openCategoryCreate,
  openCategoryEdit,
  submitCategory,
  onCategoryDelete,
} = useCategoryTree(MODULE, { prefix: 'cccms.file', onListReload: () => search() })

/* ---- 回收站：本页附件入口；附件分类入口由 useCategoryTree 管理 ---- */
// 声明在 useTable 之前：列表闭包在 setup 阶段就会执行一次
const { recycle, toggle, onRestore, onForceDelete, auth } = useRecycle('file', {
  reload: () => search(),
  ids: () => selection.value.map((row) => row.id),
  clear: () => {
    selection.value = []
  },
})

const { list, loading, total, page, limit, selection, load, search, onPageChange, onLimitChange, onSelectionChange } =
  useTable<FileRow, Query>({
    api: (params) => fileList({ ...params, category_id: currentId.value, trashed: recycle.value ? 1 : 0 }),
    initialQuery: { original_name: '', ext: '', start: '', end: '' },
  })

/* ---- 上传（弹窗 + 队列，手动提交） ---- */
const uploadVisible = ref(false)
/** 已上传完成的项（ArtUpload 的 v-model）；关弹窗时清空 */
const uploadItems = ref<ArtUploadItem[]>([])
/**
 * 正在上传的文件数：`ArtUpload` 串行调用 `uploadFile`，正常只会是 0 / 1。
 *
 * 用计数而不是布尔：布尔会在「第一条传完」时就被置回 false，队列还在跑却允许关窗。
 */
const uploadingCount = ref(0)
const uploading = computed(() => uploadingCount.value > 0)
/** 上传直接落到左侧选中的分类（全部/未分类 → 0） */
function uploadCategory(): number {
  return currentId.value > 0 ? currentId.value : 0
}

/**
 * 单个文件的上传实现，由 `ArtUpload` 逐条调用。
 *
 * 体积决定走单请求还是分片（不分成两个按钮）：两个分支都会把进度回传，
 * 分片按「已传片数 / 总片数」折算，续传时已收到的片也算在内。
 */
async function uploadFile(file: File, onProgress: (percent: number) => void): Promise<ArtUploadItem> {
  uploadingCount.value++
  try {
    const categoryId = uploadCategory()
    const row =
      file.size > MAX_SIZE
        ? await chunkedUpload(file, categoryId, onProgress)
        : await singleUpload(file, categoryId, onProgress)

    return {
      uid: `file-${row.id}`,
      name: row.original_name,
      url: row.url ?? '',
      status: 'done',
      percent: 100,
      size: row.size,
      detail: row,
    }
  } finally {
    uploadingCount.value--
  }
}

/** 队列跑完：刷新列表（成功的已经落库）；全失败时列表不动 */
function onUploadFinish(): void {
  if (uploadItems.value.length === 0) {
    return
  }
  ElMessage.success(t('cccms.file.uploadSuccess'))
  search()
}

/**
 * 关弹窗前拦一道：还有文件在传时不让走。
 *
 * 用 `before-close` 而不是只拦底部的「关闭」按钮：X、Esc、点遮罩都会走这里，
 * 队列在传时关掉弹窗会让进度与结果无人接收。
 */
function guardUploadClose(done: () => void): void {
  if (uploading.value) {
    ElMessage.warning(t('cccms.file.uploadingTip'))
    return
  }
  uploadItems.value = []
  done()
}

/** 底部「关闭」按钮：与 X 同一条路径，避免两处判断各写一遍 */
function closeUpload(): void {
  guardUploadClose(() => {
    uploadVisible.value = false
  })
}

async function singleUpload(file: File, categoryId: number, onProgress: (percent: number) => void): Promise<FileRow> {
  const form = new FormData()
  form.append('file', file)
  form.append('category_id', String(categoryId))

  return fileUpload(form, onProgress)
}

async function chunkedUpload(file: File, categoryId: number, onProgress: (percent: number) => void): Promise<FileRow> {
  if (!userStore.hasAuth('cccms:file:upload:chunk')) {
    ElMessage.warning(t('cccms.file.uploadChunkNoPermission'))
    throw new Error(t('cccms.file.uploadChunkNoPermission'))
  }

  const chunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE))

  // 秒传指纹：只有体积可控时才整文件读进内存算 SHA-1；WebCrypto 需要安全上下文
  // （HTTPS / localhost），非安全环境算不出来就跳过秒传（不影响分片续传）。
  let hash = ''
  if (file.size <= HASH_LIMIT && typeof crypto !== 'undefined' && crypto.subtle) {
    try {
      hash = await sha1Hex(file)
    } catch {
      hash = ''
    }
  }

  const init = await fileUploadInit({ name: file.name, size: file.size, chunks, hash, category_id: categoryId })
  if (init.instant && init.file) {
    // 秒传：一片都不用传，直接算完成
    onProgress(100)
    return init.file
  }

  const uploadId = init.upload_id as string
  const received = new Set(init.received ?? [])
  // 进度按「已完成片数」算：续传时已收到的片先计入，之后每补一片 +1。
  // 不能用 received.size + 当前下标 —— 跳过的片会被重复计数（续传时进度虚高）。
  let finished = received.size
  onProgress(Math.round((finished / chunks) * 100))
  for (let i = 0; i < chunks; i++) {
    // 断点续传：服务端返回已收到的分片序号，跳过它们只补缺的
    if (received.has(i)) {
      continue
    }
    const start = i * CHUNK_SIZE
    const blob = file.slice(start, Math.min(start + CHUNK_SIZE, file.size))
    await fileUploadChunk(uploadId, i, blob, `${file.name}.part${i}`)
    finished++
    onProgress(Math.round((finished / chunks) * 100))
  }

  const merged = await fileUploadComplete(uploadId)
  onProgress(100)

  return merged.file
}

/** SHA-1 十六进制（与服务端 sha1_file 同口径，用于 init 阶段秒传） */
async function sha1Hex(file: Blob): Promise<string> {
  const buf = await file.arrayBuffer()
  const digest = await crypto.subtle.digest('SHA-1', buf)

  return Array.from(new Uint8Array(digest))
    .map((byte) => byte.toString(16).padStart(2, '0'))
    .join('')
}

/* ---- 移动到分类 ---- */
const moveVisible = ref(false)
const moveTarget = ref(0)

function openMove(): void {
  moveTarget.value = currentId.value > 0 ? currentId.value : 0
  moveVisible.value = true
}

async function submitMove(): Promise<void> {
  const ids = selection.value.map((row) => row.id)
  if (!ids.length) {
    return
  }
  saving.value = true
  try {
    await fileMove(ids, moveTarget.value)
    ElMessage.success(t('cccms.file.moveSuccess', { count: ids.length }))
    moveVisible.value = false
    // 表格未开 reserve-selection，刷新后勾选会自动清空
    load()
  } finally {
    saving.value = false
  }
}

/* ---- 预览 ---- */
const previewVisible = ref(false)
const previewUrl = ref('')
const previewTitle = ref(t('cccms.file.preview'))
/** 对话框里用的 blob URL（私有附件），关闭时释放 */
let dialogObjectUrl = ''

/**
 * 公开附件直接给直链；私有附件先带 token 取 blob。
 *
 * 私有附件的直链会被后端 403，且 `<img>` / `iframe` 带不了 Bearer 头 —— 只能取字节再渲染。
 */
async function resolveUrl(row: FileRow): Promise<string> {
  if (row.is_public === 1) {
    return row.url
  }
  try {
    return await fileBlobUrl(row.id)
  } catch {
    ElMessage.error(t('cccms.file.privatePreviewFailed'))
    return ''
  }
}

/** 图片由 preview 列的 el-image 内置查看器负责；PDF 用对话框内嵌，其余回退到新窗口 */
async function openPreview(row: FileRow): Promise<void> {
  const url = await resolveUrl(row)
  if (!url) {
    return
  }

  if (row.is_pdf) {
    dialogObjectUrl = url.startsWith('blob:') ? url : ''
    previewUrl.value = url
    previewTitle.value = row.original_name || t('cccms.file.pdfPreview')
    previewVisible.value = true
    return
  }

  openUrl(url)
  // 新标签页还在用这个 blob，立刻 revoke 会让它变空白；给足加载时间再释放
  if (url.startsWith('blob:')) {
    window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
  }
}

function onPreviewClosed(): void {
  if (dialogObjectUrl) {
    URL.revokeObjectURL(dialogObjectUrl)
    dialogObjectUrl = ''
  }
  previewUrl.value = ''
}

/** 下载：不论公开还是私有都走鉴权接口，文件名由后端 Content-Disposition 给出 */
async function downloadAttachment(row: FileRow): Promise<void> {
  await downloadFile('/file/download', { id: row.id }, row.original_name || row.name)
}

/**
 * 复制附件直链。
 *
 * 只对公开附件提供（菜单项按 `is_public` 显隐）：私有附件的 `/storage/...` 会被
 * `StorageGuard` 403，复制出去对方也打不开，不如不提供。
 * `row.url` 可能是相对路径（本地驱动）或绝对地址（云存储），统一转成绝对地址再复制。
 */
async function copyFileLink(row: FileRow): Promise<void> {
  if (!row.url) {
    ElMessage.warning(t('cccms.file.copyFailed'))
    return
  }
  const url = new URL(row.url, window.location.origin).href
  if (await copyText(url)) {
    ElMessage.success(t('core.common.copied'))
  } else {
    ElMessage.warning(t('cccms.file.copyFailed'))
  }
}

/**
 * 切换单个附件的公开状态。
 *
 * 用 `before-change`：请求成功才允许开关翻转，失败时开关停在原位置（不会出现
 * 「界面显示私有、实际仍公开」这种和真实状态相反的情况）。
 */
async function onTogglePublic(row: FileRow): Promise<boolean> {
  const next = row.is_public !== 1
  try {
    await fileSetPublic(row.id, next)
    row.is_public = next ? 1 : 0
    ElMessage.success(t('cccms.file.publicUpdated'))
    return true
  } catch {
    return false
  }
}

/* ---- 其它 ---- */
function openUrl(url: string): void {
  window.open(url, '_blank', 'noopener')
}

async function onDelete(id: number): Promise<void> {
  await fileDelete(id)
  ElMessage.success(t('cccms.file.deleteSuccess'))
  load()
}

/* ---- 行右键菜单 ---- */
/**
 * 右键菜单项：与操作列同源，只是不用先把鼠标移到最右侧。
 *
 * 删除走 `confirmDanger` 而不是直接用 `el-popconfirm`：右键菜单是「点一下就没」的形态，
 * 菜单项本身放不下二次确认的 popover（点菜单项时菜单会先关掉）。
 *
 * 参数收 `Record<string, any>` 而不是 `FileRow`：插槽里给的是 ArtTable 的通用行类型
 * （组件不是泛型的），在函数入口转一次比在模板里塞断言干净。
 */
function contextMenuItems(row: Record<string, any>): ArtContextMenuItem[] {
  const file = row as FileRow

  return [
    {
      key: 'preview',
      label: file.is_pdf ? t('cccms.file.preview') : t('cccms.file.view'),
      icon: 'icon-view',
    },
    { key: 'download', label: t('cccms.file.download'), icon: 'icon-download' },
    {
      key: 'copy-link',
      label: t('cccms.file.copyLink'),
      icon: 'ri-link-m',
      // 私有附件的直链会被 403，复制了也打不开
      visible: file.is_public === 1,
    },
    {
      key: 'delete',
      label: t('core.common.delete'),
      icon: 'icon-delete',
      danger: true,
      divided: true,
      // 回收站里的「删除」语义是彻底删除，统一走工具栏入口，避免误操作
      visible: !recycle.value && userStore.hasAuth('cccms:file:delete'),
    },
  ]
}

async function onContextCommand(key: string, row: Record<string, any>): Promise<void> {
  const file = row as FileRow

  if (key === 'preview') {
    await openPreview(file)
  } else if (key === 'download') {
    await downloadAttachment(file)
  } else if (key === 'copy-link') {
    await copyFileLink(file)
  } else if (key === 'delete') {
    if (!(await confirmDanger(t('cccms.file.deleteConfirm'), t('core.common.tip')))) {
      return
    }
    await onDelete(file.id)
  }
}

/* ---- 缩略图视图 ---- */
/**
 * 网格项：`url` 只给公开附件 —— 私有附件的直链会被 `StorageGuard` 403，
 * 交给 `<el-image>` 只会拿到一张裂图，不如直接显示扩展名块。
 */
const fileItems = computed<ArtFileItem[]>(() =>
  list.value.map((row) => ({
    id: row.id,
    name: row.original_name || row.name,
    url: row.is_public === 1 ? row.url : '',
    // 视频用截帧封面、图片用小图；都没有就不给 thumb，ArtFileList 会回退到
    // 原图（图片）或扩展名块（视频，拿 mp4 的 url 当图片渲染只会得到裂图）
    thumb: row.is_public !== 1 ? undefined : row.is_video ? row.cover_url || '' : row.thumb_url || '',
    is_video: Boolean(row.is_video),
    size: row.size,
    ext: row.ext,
    updatedAt: row.create_time,
    raw: row as unknown as Record<string, unknown>,
  })),
)

/** 勾选集合双向同步：表格（ArtTable）存整行，网格（ArtFileList）只认 id */
const selectedIds = computed(() => selection.value.map((row) => row.id))

function onGridSelection(ids: Array<number | string>): void {
  const byId = new Map(list.value.map((row) => [row.id, row]))
  selection.value = ids.map((id) => byId.get(Number(id))).filter((row): row is FileRow => Boolean(row))
}

function asRow(item: ArtFileItem): FileRow | undefined {
  return item.raw as FileRow | undefined
}

/** 双击打开：与操作列的「查看 / 预览」同一个入口（PDF 弹窗、其余新窗口） */
function onGridOpen(item: ArtFileItem): void {
  const row = asRow(item)
  if (row) {
    void openPreview(row)
  }
}

/**
 * 网格右键菜单：`ArtFileList` 的菜单项是整表共用的，没法按行显隐，
 * 「复制链接只对公开附件有效」这条规则改在命令处理里判断。
 */
const gridContextItems = computed<ArtContextMenuItem[]>(() => [
  { key: 'preview', label: t('cccms.file.view'), icon: 'icon-view' },
  { key: 'download', label: t('cccms.file.download'), icon: 'icon-download' },
  { key: 'copy-link', label: t('cccms.file.copyLink'), icon: 'ri-link-m' },
  {
    key: 'delete',
    label: t('core.common.delete'),
    icon: 'icon-delete',
    danger: true,
    divided: true,
    visible: !recycle.value && userStore.hasAuth('cccms:file:delete'),
  },
])

async function onGridCommand(key: string, item: ArtFileItem): Promise<void> {
  const row = asRow(item)
  if (!row) {
    return
  }
  if (key === 'copy-link' && row.is_public !== 1) {
    ElMessage.warning(t('cccms.file.copyPrivateTip'))
    return
  }
  await onContextCommand(key, row)
}

loadCategories()
</script>

<style scoped>
.toolbar-tip {
  font-size: 12px;
  color: var(--art-muted);
}

/* ---- 缩略图视图 ---- */
/*
 * 缩略图区域本身也是一块「卡片」。
 * 表格视图里白色是由 el-table 自己的底色撑出来的，切到缩略图后这块区域没有底色，
 * 就直接露出页面底灰，工具栏、缩略图、分页看起来是「浮在灰底上」的一堆碎片。
 * 补齐底色 + 圆角 + 内边距后，两个视图切换时观感一致。
 */
.file-grid {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 10px;
  min-height: 0;
  padding: 12px;
  background: var(--art-card-bg);
  border-radius: var(--art-radius);
}

.file-grid-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

/* 回收站开关与视图切换一起靠右：批量按钮长短变化时不挤动切换器 */
.file-grid-toolbar .recycle-toggle {
  margin-left: auto;
}

.file-grid-body {
  flex: 1;
  min-height: 0;
}

.file-grid-pager {
  display: flex;
  justify-content: flex-end;
}

/* 与缩略图视图一致：透明图 / 白底图贴一层中性底色，边界才看得见 */
.file-thumb {
  width: 34px;
  height: 34px;
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

/* 视频：封面 + 播放角标（角标只是提示，别挡住点击） */
.file-thumb-video {
  position: relative;
  display: inline-flex;
}

.file-thumb-play {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  color: #fff;
  background: rgb(0 0 0 / 28%);
  border-radius: 6px;
  pointer-events: none;
}

.file-thumb-icon {
  color: var(--art-muted);
}

/* PDF 预览：暗色模式下强制浏览器阅读器用浅色底，避免「深底深字」看不清 */
.pdf-frame {
  width: 100%;
  height: 72vh;
  background: var(--art-card-bg);
  border: 0;
  color-scheme: light;
}

/* ---- 分类树节点 ---- */
.cat-node {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.cat-node-label {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cat-node-actions {
  display: flex;
  gap: 6px;
  align-items: center;
  opacity: 0;
  transition: opacity 0.15s ease;
}

.cat-node:hover .cat-node-actions {
  opacity: 1;
}

/*
 * 触屏没有 hover：这套「悬停才出现」的规则在手机上等于把目录的改/删彻底藏起来，
 * 属于功能缺失而不是观感问题。这里常显，并把 13px 图标撑成 32px 的命中区。
 */
@media (hover: none) {
  .cat-node-actions {
    opacity: 1;
  }

  .cat-node-actions :deep(.el-icon) {
    box-sizing: content-box;
    padding: 6px;
    font-size: 16px;
  }
}

.cat-node-actions :deep(.el-icon) {
  font-size: 13px;
  color: var(--art-muted);
  cursor: pointer;
}

.cat-node-actions :deep(.el-icon:hover) {
  color: var(--el-color-primary);
}
</style>
