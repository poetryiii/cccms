<script setup lang="ts">
defineOptions({ name: 'LogActionDrawer' })

import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { copyText as writeClipboard } from '@/utils/clipboard'
import ArtDescriptions, { type DescriptionItem } from '@/components/core/ArtDescriptions.vue'
import { logAction, type LogAction } from '@/api/log'
import TraceRecord from '../TraceRecord.vue'

/**
 * 链路视图（一次操作的全部请求，按时间升序）。
 *
 * 从 `index.vue` 整块搬出：拉取、截断提示、复制操作 ID、空态/失败态都是抽屉自己的状态。
 * 页面只保留 `actionVisible`（要和详情、会话互斥）与权限判断。
 *
 * 打开用 `defineExpose` 的 `open(actionId)`；页面不要传 `actionId` prop，
 * 否则「打开哪条链路」这份状态又回到页面，关闭时还得记得清空。
 */
const props = defineProps<{
  /** 操作所属会话可以继续展开成会话轨迹（`cccms:log:session` 权限） */
  canSession: boolean
}>()

const visible = defineModel<boolean>('visible', { required: true })

const emit = defineEmits<{
  'open-session': [id: string]
}>()

const { t } = useI18n({ useScope: 'global' })

/** 与后端 `LogLogic::ACTION_LIMIT` 一致，仅用于「已截断」提示 */
const ACTION_LIMIT = 500

const actionLoading = ref(false)
const actionError = ref(false)
const actionId = ref('')
const action = ref<LogAction | null>(null)
/** 请求序号：连续点开不同链路时，先发后至的旧结果不能覆盖新结果 */
let actionSeq = 0

async function loadAction(id: string, keepOnError = false): Promise<void> {
  const seq = ++actionSeq
  actionId.value = id
  actionLoading.value = true
  actionError.value = false
  if (!keepOnError) {
    action.value = null
  }

  try {
    const result = await logAction(id)
    if (seq !== actionSeq) {
      return
    }
    action.value = result
  } catch {
    if (seq !== actionSeq) {
      return
    }
    actionError.value = true
    if (!keepOnError) {
      action.value = null
    }
  } finally {
    if (seq === actionSeq) {
      actionLoading.value = false
    }
  }
}

/** 打开指定链路；权限与「同时只开一个」由调用方（页面）负责 */
async function open(id: string): Promise<void> {
  if (!id) {
    return
  }
  visible.value = true
  await loadAction(id)
}

function reloadAction(): void {
  if (actionId.value) {
    void loadAction(actionId.value, action.value !== null)
  }
}

/** 抽屉关闭即失效：迟到的响应不能把旧链路塞回下一次打开的抽屉 */
function onClosed(): void {
  actionSeq++
  actionLoading.value = false
  actionError.value = false
  action.value = null
  actionId.value = ''
}

async function copyActionId(): Promise<void> {
  const id = action.value?.action_id || actionId.value
  if (!id) {
    return
  }
  if (await writeClipboard(id)) {
    ElMessage.success(t('cccms.log.actionCopied'))
  } else {
    ElMessage.warning(t('cccms.log.actionCopyFailed'))
  }
}

/** 链路头部的统计（记录数 / 失败数 / 总耗时） */
const actionItems = computed<DescriptionItem[]>(() => {
  const data = action.value
  if (!data) {
    return []
  }

  return [
    { key: 'total', label: t('cccms.log.recordCount'), value: data.total },
    { key: 'failed', label: t('cccms.log.failedCount'), value: data.failed },
    { key: 'cost', label: t('cccms.log.totalCost'), value: `${data.cost} ms` },
  ]
})

defineExpose({ open })
</script>

<template>
  <el-drawer
    v-model="visible"
    :title="t('cccms.log.actionTitle', { id: actionId || '—' })"
    size="53vw"
    @closed="onClosed"
  >
    <div v-loading="actionLoading" class="trace-body">
      <template v-if="action">
        <ArtDescriptions :items="actionItems" :column="3" size="small" border empty-text="—">
          <template #value-failed="{ value }">
            <el-tag :type="action?.failed && action.failed > 0 ? 'danger' : 'success'" effect="light" size="small">
              {{ value }}
            </el-tag>
          </template>
        </ArtDescriptions>

        <div class="trace-toolbar">
          <el-button size="small" @click="copyActionId">
            <template #icon><i class="ri-file-copy-line" /></template>{{ t('cccms.log.actionCopy') }}
          </el-button>
          <el-button size="small" :loading="actionLoading" @click="reloadAction">
            <template #icon><i class="ri-refresh-line" /></template>{{ t('core.common.refresh') }}
          </el-button>
        </div>

        <!-- 一次操作属于某次页面会话：从这里可以继续往上看整段轨迹 -->
        <div v-if="action.session_id && props.canSession" class="trace-jump">
          <span
            >{{ t('cccms.log.sessionId') }}: <span class="log-trace">{{ action.session_id }}</span></span
          >
          <el-button link type="primary" @click="emit('open-session', action.session_id)">
            {{ t('cccms.log.viewSession') }}
          </el-button>
        </div>

        <el-alert
          v-if="action.truncated"
          class="trace-alert"
          type="warning"
          :closable="false"
          show-icon
          :title="t('cccms.log.chainTruncated', { limit: ACTION_LIMIT })"
        />

        <el-empty v-if="action.total === 0" :description="t('cccms.log.actionEmpty')">
          <div class="trace-empty-hint">{{ t('cccms.log.actionEmptyHint') }}</div>
        </el-empty>

        <el-timeline v-else class="trace-timeline">
          <el-timeline-item
            v-for="row in action.list"
            :key="row.id"
            :timestamp="row.create_time"
            :type="row.status === 1 ? 'primary' : 'danger'"
            placement="top"
          >
            <TraceRecord :row="row" />
          </el-timeline-item>
        </el-timeline>

        <div class="trace-hint">{{ t('cccms.log.chainScopeHint') }}</div>
      </template>

      <!-- 加载失败：明确区分「没有记录」与「没取到」，并给重试入口 -->
      <el-empty
        v-else-if="!actionLoading"
        :description="actionError ? t('cccms.log.chainFailed') : t('cccms.log.actionEmpty')"
      >
        <el-button size="small" @click="reloadAction">{{ t('core.common.refresh') }}</el-button>
      </el-empty>
    </div>
  </el-drawer>
</template>

<style scoped>
/* 链路视图的样式全部随组件走（页面里已无人使用）；`.log-trace` 详情/会话抽屉各留一份 */
.trace-body {
  min-height: 240px;
}

.trace-toolbar {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  margin-top: 12px;
}

.trace-alert {
  margin-top: 12px;
}

.trace-empty-hint {
  max-width: 460px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
  text-align: center;
}

.trace-hint {
  padding: 12px 0 4px;
  font-size: 12px;
  color: var(--art-muted);
}

.trace-jump {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  padding: 8px 10px;
  margin-top: 12px;
  font-size: 12px;
  color: var(--art-muted);
  background: var(--art-hover-bg);
  border-radius: calc(var(--art-radius) - 2px);
}

.trace-timeline {
  padding-left: 4px;
  margin-top: 14px;
}

.log-trace {
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  user-select: all;
}
</style>
