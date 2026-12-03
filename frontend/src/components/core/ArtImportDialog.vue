<template>
  <el-dialog
    :model-value="modelValue"
    :title="title || t('cccms.import.title')"
    width="720px"
    :close-on-click-modal="false"
    append-to-body
    destroy-on-close
    @update:model-value="onUpdate"
    @closed="onClosed"
  >
    <!-- 第一步：拿模板 → 选文件 → 校验。模板和上传放在同一条，用户不用来回找 -->
    <div class="art-import__step">
      <div class="art-import__head">
        <span class="art-import__index">1</span>
        <span>{{ t('cccms.import.stepFile') }}</span>
        <el-button link type="primary" @click="onTemplate">{{ t('cccms.import.downloadTemplate') }}</el-button>
      </div>
      <p class="art-import__hint">{{ t('cccms.import.templateHint') }}</p>
      <el-upload
        ref="uploadRef"
        drag
        accept=".csv"
        :auto-upload="false"
        :show-file-list="false"
        :limit="1"
        :on-change="onFileChange"
      >
        <div class="art-import__drop">
          <i class="ri-upload-cloud-2-line" />
          <p>{{ file ? file.name : t('cccms.import.chooseFile') }}</p>
        </div>
      </el-upload>
      <div class="art-import__actions">
        <el-button type="primary" :loading="validating" :disabled="!file" @click="onValidate">
          {{ validating ? t('cccms.import.validating') : t('cccms.import.validate') }}
        </el-button>
        <span v-if="uploadPercent > 0 && uploadPercent < 100" class="art-import__hint">
          {{ t('cccms.import.uploadPercent', { percent: uploadPercent }) }}
        </span>
      </div>
    </div>

    <!-- 第二步：行级校验结果。错误能定位到行，用户照着原表改完重传即可 -->
    <div v-if="result" class="art-import__step">
      <div class="art-import__head">
        <span class="art-import__index">2</span>
        <span>{{ t('cccms.import.stepValidate') }}</span>
      </div>
      <div class="art-import__stats">
        <el-tag type="info" effect="plain">{{ t('cccms.import.totalRows') }}：{{ result.total }}</el-tag>
        <el-tag type="success" effect="plain">{{ t('cccms.import.validRows') }}：{{ result.valid }}</el-tag>
        <el-tag :type="result.invalid > 0 ? 'danger' : 'info'" effect="plain">
          {{ t('cccms.import.invalidRows') }}：{{ result.invalid }}
        </el-tag>
      </div>

      <el-table v-if="result.errors.length > 0" :data="result.errors" size="small" border max-height="260">
        <el-table-column prop="row" :label="t('cccms.import.rowNo')" width="80" />
        <el-table-column prop="label" :label="t('cccms.import.column')" width="130" />
        <el-table-column prop="value" :label="t('cccms.import.value')" min-width="120" show-overflow-tooltip />
        <el-table-column prop="message" :label="t('cccms.import.reason')" min-width="220" show-overflow-tooltip />
      </el-table>
      <el-alert
        v-if="result.invalid > 0"
        type="warning"
        :closable="false"
        show-icon
        :title="t('cccms.import.invalidHint')"
        class="art-import__alert"
      />
      <el-alert
        v-if="result.truncated"
        type="info"
        :closable="false"
        show-icon
        :title="t('cccms.import.truncated')"
        class="art-import__alert"
      />

      <div class="art-import__actions">
        <el-button
          type="primary"
          :loading="executing"
          :disabled="result.valid === 0 || status !== null"
          @click="onExecute"
        >
          {{ executing ? t('cccms.import.importing') : t('cccms.import.startImport') }}
        </el-button>
        <span class="art-import__hint">{{ t('cccms.import.executeHint') }}</span>
      </div>
    </div>

    <!-- 第三步：异步执行状态 + 结果下载 -->
    <div v-if="status" class="art-import__step">
      <div class="art-import__head">
        <span class="art-import__index">3</span>
        <span>{{ t('cccms.import.stepResult') }}</span>
      </div>
      <div class="art-import__stats">
        <el-tag :type="stateTagType" effect="plain">{{ stateLabel }}</el-tag>
        <el-tag v-if="status.attempts > 1" type="info" effect="plain">
          {{ t('cccms.import.attempts', { attempts: status.attempts, max: status.max_attempts }) }}
        </el-tag>
      </div>

      <template v-if="status.summary">
        <div class="art-import__stats">
          <el-tag type="success" effect="plain">{{ t('cccms.import.successRows') }}：{{ status.summary.success }}</el-tag>
          <el-tag type="info" effect="plain">{{ t('cccms.import.skipRows') }}：{{ status.summary.skip }}</el-tag>
          <el-tag :type="status.summary.failed > 0 ? 'danger' : 'info'" effect="plain">
            {{ t('cccms.import.failedRows') }}：{{ status.summary.failed }}
          </el-tag>
          <span class="art-import__hint">{{ status.summary.finished_at }}</span>
        </div>
      </template>

      <el-alert
        v-if="status.error"
        type="error"
        :closable="false"
        show-icon
        :title="status.error"
        class="art-import__alert"
      />

      <div class="art-import__actions">
        <el-button v-if="status.has_report" type="primary" :loading="downloading" @click="onDownload">
          {{ t('cccms.import.downloadResult') }}
        </el-button>
        <span v-if="status.state === 'pending' || status.state === 'running' || status.state === 'retry'" class="art-import__hint">
          {{ t('cccms.import.runningHint') }}
        </span>
      </div>
    </div>

    <template #footer>
      <el-button @click="onUpdate(false)">{{ t('core.common.close') }}</el-button>
      <el-button :disabled="busy" @click="reset">{{ t('cccms.import.reset') }}</el-button>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import {
  importDownload,
  importExecute,
  importStatus,
  importTemplate,
  importValidate,
  type ImportState,
  type ImportStatusResult,
  type ImportValidateResult,
} from '@/api/import'

/**
 * 统一导入对话框（模板 → 校验 → 异步执行 → 结果下载）。
 *
 * 为什么做成一个通用组件而不是每个页面各写一份：
 * 导入的四段式后端是统一的（`/import/actions/*`），页面差异只有「导入类型」；
 * 各页面自己写就一定会分叉 —— 有的忘了下载模板、有的不显示行号、
 * 有的把「校验通过 0 行」也提交上去跑一次空作业。
 *
 * 三类状态各自独立：文件（本地）、校验结果（同步返回）、任务状态（轮询）。
 * 任一环节失败只清空它自己之后的状态，用户不必从头再走一遍。
 */
const props = withDefaults(
  defineProps<{
    modelValue: boolean
    /** 导入类型，如 `cccms:dict_item`；由使用方页面决定 */
    type: string
    title?: string
  }>(),
  { title: '' },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  /** 导入完成（成功或失败都算）：页面据此刷新列表 */
  done: []
}>()

const { t } = useI18n({ useScope: 'global' })

/** 轮询间隔与上限：2s × 150 = 5 分钟，超过就停（作业中心仍能查到最终结果） */
const POLL_INTERVAL = 2000
const POLL_LIMIT = 150

const uploadRef = ref<{ clearFiles: () => void } | null>(null)
const file = ref<File | null>(null)
const uploadPercent = ref(0)
const validating = ref(false)
const executing = ref(false)
const downloading = ref(false)
const result = ref<ImportValidateResult | null>(null)
const status = ref<ImportStatusResult | null>(null)

let timer: ReturnType<typeof setInterval> | null = null
let polls = 0

const busy = computed(() => validating.value || executing.value || downloading.value)

const STATE_LABELS: Record<ImportState, string> = {
  pending: 'taskStatePending',
  running: 'taskStateRunning',
  done: 'taskStateDone',
  retry: 'taskStateRetry',
  dead: 'taskStateDead',
}

const stateLabel = computed(() => (status.value ? t(`cccms.import.${STATE_LABELS[status.value.state]}`) : ''))

const stateTagType = computed(() => {
  switch (status.value?.state) {
    case 'done':
      return 'success'
    case 'dead':
      return 'danger'
    case 'retry':
      return 'warning'
    default:
      return 'info'
  }
})

function onUpdate(value: boolean): void {
  emit('update:modelValue', value)
}

function onFileChange(uploadFile: { raw?: File }): void {
  file.value = uploadFile.raw ?? null
  // 换文件后上一次的校验结果与任务状态都不再适用
  result.value = null
  status.value = null
  uploadPercent.value = 0
  stopPolling()
}

async function onTemplate(): Promise<void> {
  try {
    await importTemplate(props.type)
  } catch {
    ElMessage.error(t('cccms.import.templateFailed'))
  }
}

async function onValidate(): Promise<void> {
  if (!file.value) {
    return
  }

  validating.value = true
  uploadPercent.value = 0
  try {
    result.value = await importValidate(props.type, file.value, (percent) => {
      uploadPercent.value = percent
    })
    if (result.value.valid === 0) {
      ElMessage.warning(t('cccms.import.nothingToImport'))
    }
  } catch {
    result.value = null
    ElMessage.error(t('cccms.import.validateFailed'))
  } finally {
    validating.value = false
    uploadPercent.value = 0
  }
}

async function onExecute(): Promise<void> {
  if (!result.value || result.value.valid === 0) {
    return
  }

  executing.value = true
  try {
    const { id } = await importExecute(props.type, result.value.token)
    await poll(id)
  } catch {
    ElMessage.error(t('cccms.import.executeFailed'))
  } finally {
    executing.value = false
  }
}

/**
 * 轮询任务状态。
 *
 * 用 `setInterval` 而不是递归 `setTimeout`：这里没有「上一轮没回来就跳过」的需求 ——
 * `http.get` 自带 in-flight 去重，同一 id 的并发查询会被合并成一次。
 */
async function poll(id: number): Promise<void> {
  stopPolling()
  polls = 0

  const tick = async (): Promise<void> => {
    polls++
    try {
      status.value = await importStatus(id)
    } catch {
      stopPolling()
      ElMessage.error(t('cccms.import.pollFailed'))

      return
    }

    if (status.value.summary) {
      emit('done')
    }
    if (status.value.state === 'done' || status.value.state === 'dead' || polls >= POLL_LIMIT) {
      stopPolling()
      if (status.value.state === 'done') {
        ElMessage.success(t('cccms.import.finished'))
      }
    }
  }

  await tick()
  if (status.value?.state === 'done' || status.value?.state === 'dead') {
    return
  }
  timer = setInterval(() => void tick(), POLL_INTERVAL)
}

function stopPolling(): void {
  if (timer !== null) {
    clearInterval(timer)
    timer = null
  }
}

async function onDownload(): Promise<void> {
  if (!status.value) {
    return
  }

  downloading.value = true
  try {
    await importDownload(status.value.id)
  } catch {
    ElMessage.error(t('cccms.import.downloadFailed'))
  } finally {
    downloading.value = false
  }
}

/** 清空全部状态：换一份文件重新走流程 */
function reset(): void {
  stopPolling()
  uploadRef.value?.clearFiles()
  file.value = null
  result.value = null
  status.value = null
  uploadPercent.value = 0
  polls = 0
}

function onClosed(): void {
  stopPolling()
  // 弹窗是被 destroy-on-close 销毁的，但外部 timer 不会跟着停，必须显式清掉
  reset()
}

onBeforeUnmount(stopPolling)
</script>

<style scoped>
.art-import__step {
  padding: 12px 0;
  border-top: 1px dashed var(--art-border);
}

.art-import__step:first-child {
  padding-top: 0;
  border-top: none;
}

.art-import__head {
  display: flex;
  gap: 8px;
  align-items: center;
  margin-bottom: 8px;
  font-weight: 600;
  color: var(--art-main);
}

.art-import__index {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  font-size: 12px;
  color: #fff;
  background: var(--el-color-primary);
  border-radius: 50%;
}

.art-import__hint {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--art-sub);
}

.art-import__drop {
  padding: 16px 0;
  color: var(--art-sub);
}

.art-import__drop i {
  font-size: 28px;
}

.art-import__drop p {
  margin: 6px 0 0;
  font-size: 13px;
}

.art-import__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-top: 12px;
}

.art-import__stats {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 8px;
}

.art-import__alert {
  margin-top: 8px;
}
</style>
