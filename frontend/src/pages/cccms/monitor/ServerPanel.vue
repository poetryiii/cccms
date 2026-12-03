<template>
  <div v-loading="loading" class="srv">
    <!-- 越线只在后端判定（`warn`），这里只按标记上色，避免和 Prometheus 告警阈值漂移 -->
    <div class="srv__note">
      <span>{{ t('cccms.monitor.serverSubtitle') }}</span>
      <small v-if="data">{{ t('cccms.monitor.serverSampledAt', { time: data.time }) }}</small>
    </div>

    <div class="srv__gauges">
      <div v-for="item in gauges" :key="item.key" class="srv__gauge">
        <div class="srv__gauge-head">
          <span>{{ item.label }}</span>
          <small v-if="item.hint">{{ item.hint }}</small>
        </div>
        <b class="srv__value" :class="{ 'is-bad': item.warn }">{{ item.text }}</b>
        <el-progress
          :percentage="item.percentage"
          :status="item.warn ? 'exception' : undefined"
          :stroke-width="6"
          :show-text="false"
        />
        <small class="srv__foot">
          {{ t('cccms.monitor.threshold', { n: item.threshold }) }}
          <template v-if="item.foot"> · {{ item.foot }}</template>
        </small>
      </div>
    </div>

    <section class="srv__panel">
      <h3 class="srv__panel-head">{{ t('cccms.monitor.machine') }}</h3>
      <ArtDescriptions :items="machineItems" :column="2" size="small" border :empty-text="dash" />
    </section>

    <div class="srv__panels">
      <section class="srv__panel">
        <h3 class="srv__panel-head">{{ t('cccms.monitor.redisInfo') }}</h3>
        <ArtDescriptions v-if="data?.redis" :items="redisItems" :column="2" size="small" border :empty-text="dash">
          <template #value-blockedClients="{ value }">
            <span :class="{ 'is-bad': (data?.redis?.blocked_clients ?? 0) > 0 }">{{ value }}</span>
          </template>
          <template #value-evictedKeys="{ value }">
            <span :class="{ 'is-bad': (data?.redis?.evicted_keys ?? 0) > 0 }">{{ value }}</span>
          </template>
          <template #value-rejectedConnections="{ value }">
            <span :class="{ 'is-bad': (data?.redis?.rejected_connections ?? 0) > 0 }">{{ value }}</span>
          </template>
        </ArtDescriptions>
        <el-empty v-else :description="t('cccms.monitor.noRedis')" :image-size="60" />
      </section>

      <section class="srv__panel">
        <h3 class="srv__panel-head">{{ t('cccms.monitor.mysqlInfo') }}</h3>
        <ArtDescriptions v-if="data?.mysql" :items="mysqlItems" :column="2" size="small" border :empty-text="dash">
          <template #value-connectionUsage="{ value }">
            <span :class="{ 'is-bad': data?.warn.connections }">{{ value }}%</span>
          </template>
          <template #value-slowQueries="{ value }">
            <span :class="{ 'is-bad': (data?.mysql?.slow_queries ?? 0) > 0 }">{{ value }}</span>
          </template>
          <template #value-abortedConnects="{ value }">
            <span :class="{ 'is-bad': (data?.mysql?.aborted_connects ?? 0) > 0 }">{{ value }}</span>
          </template>
        </ArtDescriptions>
        <el-empty v-else :description="t('cccms.monitor.noMysql')" :image-size="60" />
      </section>
    </div>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:monitor-server' })

import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import ArtDescriptions, { type DescriptionItem } from '@/components/core/ArtDescriptions.vue'
import { monitorServer, type MonitorServer } from '@/api/monitor'

const { t } = useI18n({ useScope: 'global' })

const data = ref<MonitorServer | null>(null)
const loading = ref(false)

const dash = computed(() => t('cccms.monitor.dash'))

/** 后端给的是 0~100 的百分比；进度条只接受这个区间 */
function clamp(value: number | null | undefined): number {
  return Math.min(100, Math.max(0, value ?? 0))
}

function percentText(value: number | null | undefined): string {
  return typeof value === 'number' ? `${value}%` : t('cccms.monitor.dash')
}

function number(value: number | null | undefined): string {
  return typeof value === 'number' ? String(value) : t('cccms.monitor.dash')
}

/** 字节：保留一位小数就够看，大于 100 时不再带小数（避免「512.3 GB」这种噪声） */
function bytes(value: number | null | undefined): string {
  if (typeof value !== 'number' || value <= 0) {
    return '0 B'
  }
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']
  const index = Math.min(units.length - 1, Math.floor(Math.log(value) / Math.log(1024)))
  const size = value / 1024 ** index

  return `${index === 0 || size >= 100 ? Math.round(size) : size.toFixed(1)} ${units[index]}`
}

/** 秒 → 人可读时长；未知（非 Linux）显示「—」而不是 0 */
function duration(seconds: number | null | undefined): string {
  if (typeof seconds !== 'number' || seconds <= 0) {
    return t('cccms.monitor.dash')
  }
  const days = Math.floor(seconds / 86400)
  const hours = Math.floor((seconds % 86400) / 3600)
  const minutes = Math.floor((seconds % 3600) / 60)
  if (days > 0) {
    return `${days}d ${hours}h`
  }
  if (hours > 0) {
    return `${hours}h ${minutes}m`
  }

  return `${minutes}m`
}

const gauges = computed(() => {
  const d = data.value
  const mysqlUsage = d?.mysql?.connection_usage ?? null

  return [
    {
      key: 'cpu',
      label: t('cccms.monitor.cpu'),
      hint: d?.cpu.cores ? t('cccms.monitor.cpuCores', { n: d.cpu.cores }) : '',
      text: percentText(d?.cpu.percent ?? null),
      percentage: clamp(d?.cpu.percent),
      warn: d?.warn.cpu ?? false,
      threshold: d?.thresholds.cpu ?? 0,
      foot: d?.cpu.load ? `${t('cccms.monitor.load')} ${d.cpu.load.join(' / ')}` : '',
    },
    {
      key: 'memory',
      label: t('cccms.monitor.memory'),
      hint: '',
      text: percentText(d?.memory.percent ?? null),
      percentage: clamp(d?.memory.percent),
      warn: d?.warn.memory ?? false,
      threshold: d?.thresholds.memory ?? 0,
      foot:
        d?.memory.total && d.memory.available !== null
          ? t('cccms.monitor.memoryUsage', { available: bytes(d.memory.available), total: bytes(d.memory.total) })
          : '',
    },
    {
      key: 'disk',
      label: t('cccms.monitor.disk'),
      hint: '',
      text: percentText(d?.disk.used_percent ?? null),
      percentage: clamp(d?.disk.used_percent),
      warn: d?.warn.disk ?? false,
      threshold: d?.thresholds.disk ?? 0,
      foot:
        d?.disk.total && d.disk.free !== null
          ? t('cccms.monitor.diskUsage', { free: bytes(d.disk.free), total: bytes(d.disk.total) })
          : '',
    },
    {
      key: 'connections',
      label: t('cccms.monitor.connectionUsage'),
      hint: d?.mysql ? `${d.mysql.threads_connected} / ${d.mysql.max_connections}` : '',
      text: percentText(mysqlUsage),
      percentage: clamp(mysqlUsage),
      warn: d?.warn.connections ?? false,
      threshold: d?.thresholds.connections ?? 0,
      foot: '',
    },
  ]
})

const loadText = computed(() => {
  const load = data.value?.cpu.load

  return load ? load.map((item) => item.toFixed(2)).join(' / ') : t('cccms.monitor.dash')
})

const phpText = computed(() => {
  const php = data.value?.php
  if (!php) {
    return t('cccms.monitor.dash')
  }

  return `${php.version} (${php.sapi}) · ${t('cccms.monitor.phpWorkers', { n: php.workers })}`
})

const phpMemoryText = computed(() => {
  const php = data.value?.php
  if (!php) {
    return t('cccms.monitor.dash')
  }

  // memory_limit = -1 时 parseBytes 返回 0，表示不限制
  return t('cccms.monitor.phpMemory', {
    used: bytes(php.memory_used),
    limit: php.memory_limit > 0 ? bytes(php.memory_limit) : '∞',
  })
})

/* ---- 三个描述列表：只把值算好，空值兜底与 label 由 ArtDescriptions 统一处理 ---- */
const machineItems = computed<DescriptionItem[]>(() => {
  const d = data.value

  return [
    { key: 'osName', label: t('cccms.monitor.osName'), value: d?.os.name },
    { key: 'osRelease', label: t('cccms.monitor.osRelease'), value: d?.os.release },
    { key: 'arch', label: t('cccms.monitor.arch'), value: d?.os.arch },
    { key: 'host', label: t('cccms.monitor.host'), value: d?.os.host },
    { key: 'load', label: t('cccms.monitor.load'), value: loadText.value },
    { key: 'processes', label: t('cccms.monitor.processes'), value: number(d?.processes) },
    { key: 'uptime', label: t('cccms.monitor.uptime'), value: duration(d?.uptime) },
    { key: 'php', label: t('cccms.monitor.php'), value: phpText.value },
    {
      key: 'phpMemory',
      label: t('cccms.monitor.phpMemoryLabel'),
      value: phpMemoryText.value,
      span: 2,
    },
  ]
})

/** Redis：三项越线值保留 `is-bad` 红字，走 `value-<key>` 插槽 */
const redisItems = computed<DescriptionItem[]>(() => {
  const r = data.value?.redis

  return [
    { key: 'usedMemory', label: t('cccms.monitor.usedMemory'), value: bytes(r?.used_memory) },
    { key: 'peakMemory', label: t('cccms.monitor.peakMemory'), value: bytes(r?.used_memory_peak) },
    { key: 'connectedClients', label: t('cccms.monitor.connectedClients'), value: r?.connected_clients },
    { key: 'blockedClients', label: t('cccms.monitor.blockedClients'), value: r?.blocked_clients },
    { key: 'opsPerSecond', label: t('cccms.monitor.opsPerSecond'), value: r?.ops_per_second },
    {
      key: 'keyspace',
      label: t('cccms.monitor.keyspace'),
      value: r ? `${r.keyspace_hits} / ${r.keyspace_misses}` : '',
    },
    { key: 'evictedKeys', label: t('cccms.monitor.evictedKeys'), value: r?.evicted_keys },
    {
      key: 'rejectedConnections',
      label: t('cccms.monitor.rejectedConnections'),
      value: r?.rejected_connections,
    },
    { key: 'uptime', label: t('cccms.monitor.duration'), value: duration(r?.uptime_seconds), span: 2 },
  ]
})

/** MySQL：连接占用率按告警标记上色，慢查询 / 中断连接按「>0 即红」 */
const mysqlItems = computed<DescriptionItem[]>(() => {
  const m = data.value?.mysql

  return [
    { key: 'version', label: t('cccms.monitor.version'), value: m?.version },
    { key: 'maxConnections', label: t('cccms.monitor.maxConnections'), value: m?.max_connections },
    {
      key: 'threads',
      label: t('cccms.monitor.threads'),
      value: m ? `${m.threads_connected} / ${m.threads_running}` : '',
    },
    { key: 'connectionUsage', label: t('cccms.monitor.connectionUsage'), value: m?.connection_usage },
    { key: 'questions', label: t('cccms.monitor.questions'), value: m?.questions },
    { key: 'slowQueries', label: t('cccms.monitor.slowQueries'), value: m?.slow_queries },
    { key: 'abortedConnects', label: t('cccms.monitor.abortedConnects'), value: m?.aborted_connects },
    { key: 'bufferPool', label: t('cccms.monitor.bufferPool'), value: bytes(m?.buffer_pool_bytes) },
    { key: 'uptime', label: t('cccms.monitor.duration'), value: duration(m?.uptime_seconds), span: 2 },
  ]
})

async function refresh(): Promise<void> {
  loading.value = true
  try {
    data.value = await monitorServer()
  } catch {
    ElMessage.error(t('cccms.monitor.serverLoadFailed'))
  } finally {
    loading.value = false
  }
}

// 进入面板才挂载（`v-if`），首屏不会多一次 200ms 的 CPU 采样
onMounted(() => void refresh())

defineExpose({ refresh })
</script>

<style scoped>
.srv {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.srv__note {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 12px;
  align-items: baseline;
  font-size: 12px;
  color: var(--art-secondary);
}

.srv__note small {
  color: var(--art-secondary);
}

.srv__gauges {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 12px;
}

.srv__gauge {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 14px 16px;
  background: var(--art-card-bg);
  border-radius: var(--art-radius);
}

.srv__gauge-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  font-size: 12px;
  color: var(--art-secondary);
}

.srv__value {
  font-size: 20px;
  font-weight: 600;
  color: var(--art-main);
}

.srv .is-bad {
  color: #f56c6c;
}

.srv__foot {
  font-size: 11px;
  color: var(--art-secondary);
}

.srv__panels {
  display: flex;
  gap: 12px;
}

.srv__panel {
  flex: 1;
  min-width: 0;
  padding: 14px 16px;
  background: var(--art-card-bg);
  border-radius: var(--art-radius);
}

/*
 * 「主机 / 运行时」是 .srv（纵向 flex）的直接子项，却和下面并排的两块共用 .srv__panel。
 * 不覆盖的话 flex: 1 会沿着 main axis 把它纵向拉满剩余高度 —— 描述列表还在顶上，
 * 卡片背景却被撑高，看着就是「卡片下方一大片留白」。这里只让它贴合内容。
 */
.srv > .srv__panel {
  flex: none;
}

.srv__panel-head {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
}

@media (max-width: 900px) {
  .srv__panels {
    flex-direction: column;
  }
}

/* 手机端：仪表盘两列排下来，比一列到底更省滚动；卡内留白也收一档 */
@media (max-width: 768px) {
  .srv__gauges {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
  }

  .srv__gauge {
    gap: 4px;
    padding: 10px 12px;
  }

  .srv__value {
    font-size: 18px;
  }

  .srv__panel {
    padding: 12px;
  }
}
</style>
