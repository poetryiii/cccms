<script setup lang="ts">
defineOptions({ name: 'LogSessionDrawer' })

import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ArtDescriptions, { type DescriptionItem } from '@/components/core/ArtDescriptions.vue'
import { logSession, type LogRow } from '@/api/log'
import TraceRecord from '../TraceRecord.vue'

/**
 * 会话轨迹抽屉（审计视角）：一次页面会话内的操作按时间串联，操作内再展开请求。
 *
 * 从 `index.vue` 里整块搬出来：拉取、游标翻页、按操作分组、空态与失败态都是**抽屉自己的事**，
 * 页面只负责「谁能看」（权限）与「同时只开一个」（关掉详情 / 链路）。
 *
 * 页面通过 `defineExpose` 的 `open(sessionId)` 打开；不要把 `sessionId` 做成 prop ——
 * 那样页面得自己维护「打开哪条会话」，等于把状态又搬回去了。
 */
const props = defineProps<{
  /** 会话里的操作可以点进链路视图（`cccms:log:action` 权限） */
  canAction: boolean
}>()

const visible = defineModel<boolean>('visible', { required: true })

const emit = defineEmits<{
  'open-action': [id: string]
}>()

const { t } = useI18n({ useScope: 'global' })

const sessionLoading = ref(false)
const sessionError = ref(false)
const sessionId = ref('')
const sessionRows = ref<LogRow[]>([])
const sessionTotal = ref(0)
const sessionCursor = ref(0)
const sessionHasMore = ref(false)

/**
 * 请求序号：连点两条会话时，先发的请求可能后到。
 * 每次 `open()` / 关闭都会 +1，回调里比对序号，序号过期就丢弃结果。
 */
let sessionSeq = 0

interface SessionGroup {
  key: string
  actionId: string
  time: string
  cost: number
  failed: number
  rows: LogRow[]
}

/**
 * 会话记录按操作分组。
 *
 * 只合并**相邻**同 operation 的记录：会话是时间序，同一操作的请求本就连续；
 * 这样"加载更多"把同一条操作切在两页时，第二次计算仍会把它们接上，
 * 也不会因为按 action 聚合而打乱时间顺序。
 */
const sessionGroups = computed<SessionGroup[]>(() => {
  const groups: SessionGroup[] = []

  for (const row of sessionRows.value) {
    const key = row.action_id || row.trace_id || `row-${row.id}`
    let group = groups[groups.length - 1]

    if (!group || group.key !== key) {
      group = {
        key,
        actionId: row.action_id || '',
        time: row.create_time,
        cost: 0,
        failed: 0,
        rows: [],
      }
      groups.push(group)
    }

    group.rows.push(row)
    group.cost += Number(row.cost || 0)
    if (row.status !== 1) {
      group.failed++
    }
  }

  return groups
})

/** 会话头部的统计 */
const sessionItems = computed<DescriptionItem[]>(() => [
  { key: 'total', label: t('cccms.log.recordCount'), value: sessionTotal.value },
  { key: 'actions', label: t('cccms.log.sessionActions'), value: sessionGroups.value.length },
  { key: 'loaded', label: t('cccms.log.sessionLoaded'), value: sessionRows.value.length },
])

async function loadSessionPage(reset: boolean): Promise<void> {
  const id = sessionId.value
  if (!id) {
    return
  }

  const seq = ++sessionSeq
  sessionLoading.value = true
  sessionError.value = false

  if (reset) {
    sessionRows.value = []
    sessionTotal.value = 0
    sessionCursor.value = 0
    sessionHasMore.value = false
  }

  try {
    const result = await logSession({
      session_id: id,
      after_id: reset ? 0 : sessionCursor.value,
      limit: 200,
    })
    if (seq !== sessionSeq) {
      return
    }

    sessionTotal.value = result.total
    sessionCursor.value = result.next_cursor
    sessionHasMore.value = result.has_more
    sessionRows.value = reset ? result.list : [...sessionRows.value, ...result.list]
  } catch {
    if (seq !== sessionSeq) {
      return
    }
    sessionError.value = true
  } finally {
    if (seq === sessionSeq) {
      sessionLoading.value = false
    }
  }
}

/** 打开指定会话；权限与「同时只开一个」由调用方（页面）负责 */
async function open(id: string): Promise<void> {
  if (!id) {
    return
  }
  // 先记 id 再打开：避免上一次会话的旧行在新标题下闪一下
  sessionId.value = id
  visible.value = true
  await loadSessionPage(true)
}

function reloadSession(): void {
  void loadSessionPage(true)
}

/** 关闭时清空并让在途请求作废，避免下次打开时旧行闪一下 */
function onClosed(): void {
  sessionSeq++
  sessionLoading.value = false
  sessionError.value = false
  sessionRows.value = []
  sessionTotal.value = 0
  sessionCursor.value = 0
  sessionHasMore.value = false
  sessionId.value = ''
}

defineExpose({ open })
</script>

<template>
  <el-drawer
    v-model="visible"
    :title="t('cccms.log.sessionTitle', { id: sessionId || '—' })"
    size="53vw"
    @closed="onClosed"
  >
    <div v-loading="sessionLoading && sessionRows.length === 0" class="trace-body">
      <template v-if="sessionGroups.length > 0">
        <ArtDescriptions :items="sessionItems" :column="3" size="small" border empty-text="—" />

        <div class="trace-toolbar">
          <el-button size="small" :loading="sessionLoading" @click="reloadSession">
            <template #icon><i class="ri-refresh-line" /></template>{{ t('core.common.refresh') }}
          </el-button>
        </div>

        <div v-for="group in sessionGroups" :key="group.key" class="session-group">
          <div class="session-head">
            <span class="session-time">{{ group.time }}</span>
            <el-button
              v-if="group.actionId && props.canAction"
              link
              type="primary"
              @click="emit('open-action', group.actionId)"
            >
              {{ group.actionId }}
            </el-button>
            <span v-else-if="group.actionId" class="log-trace">{{ group.actionId }}</span>
            <span v-else class="session-unknown">{{ t('cccms.log.sessionUnknownAction') }}</span>
            <el-tag effect="plain" size="small">
              {{ t('cccms.log.sessionRequestCount', { count: group.rows.length }) }}
            </el-tag>
            <el-tag v-if="group.failed > 0" type="danger" effect="light" size="small">
              {{ t('cccms.log.sessionActionFailed', { count: group.failed }) }}
            </el-tag>
            <span class="session-cost">{{ group.cost }} ms</span>
          </div>
          <TraceRecord v-for="row in group.rows" :key="row.id" :row="row" />
        </div>

        <div class="session-more">
          <el-button v-if="sessionHasMore" size="small" :loading="sessionLoading" @click="loadSessionPage(false)">
            {{ t('cccms.log.sessionLoadMore') }}
          </el-button>
          <span v-else class="trace-hint">{{ t('cccms.log.sessionNoMore') }}</span>
        </div>

        <div class="trace-hint">{{ t('cccms.log.chainScopeHint') }}</div>
      </template>

      <el-empty
        v-else-if="!sessionLoading"
        :description="sessionError ? t('cccms.log.chainFailed') : t('cccms.log.sessionEmpty')"
      >
        <el-button size="small" @click="reloadSession">{{ t('core.common.refresh') }}</el-button>
      </el-empty>
    </div>
  </el-drawer>
</template>

<style scoped>
/*
 * `.trace-body` / `.trace-toolbar` / `.trace-hint` / `.log-trace` 在链路抽屉里也在用，
 * 页面各留一份 —— scoped 样式不跨组件，两处规则必须一致。
 */
.trace-body {
  min-height: 240px;
}

.trace-toolbar {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  margin-top: 12px;
}

.trace-hint {
  padding: 12px 0 4px;
  font-size: 12px;
  color: var(--art-muted);
}

.log-trace {
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  user-select: all;
}

.session-group {
  margin-top: 18px;
}

.session-group + .session-group {
  padding-top: 14px;
  border-top: 1px dashed var(--art-card-border);
}

.session-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 8px;
}

.session-time,
.session-unknown {
  font-size: 12px;
  color: var(--art-muted);
}

.session-cost {
  margin-left: auto;
  font-size: 12px;
  color: var(--art-muted);
}

.session-more {
  display: flex;
  justify-content: center;
  padding: 16px 0 4px;
}
</style>
