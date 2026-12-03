<script setup lang="ts">
defineOptions({ name: 'LogAnalysisPanel' })

import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { cssVar } from '@/utils/theme'
import { useECharts } from '@/composables/useECharts'
import { logDeviceAnalysis, logLoginAnalysis } from '@/api/log'
import { riskKeyOf, riskTagTone } from './log-format'

/**
 * 日志页的两个分析面板：登录安全（失败趋势 / TOP 账号 / TOP IP / 异地登录）与
 * 设备风险（设备交换 / 跨国跳跃 / 机房代理出口）。
 *
 * 两块合并成一个组件、而不是各拆一个，理由很实际：
 *   - 它们共用同一批 `.analysis-*` 样式（卡片 / 面板 / 栅格 / 提示）；scoped 样式不跨组件，
 *     拆成两个文件就得把这段 CSS 抄两遍，或者提到全局样式表里 —— 前者必然漂移，后者污染全局。
 *   - 共用同一个「统计天数」语义（7 / 30 / 90 天），一个面板改天数、另一个面板也要跟着换。
 *
 * 组件常驻挂载（不随 tab 卸载）：首屏不带任何请求，`watch(tab)` 首次切到分析页才拉数据，
 * 这一点与原实现一致 —— 图表实例的生命周期也因此只在「容器真的出现」时初始化。
 */
const props = defineProps<{
  tab: 'operation' | 'login' | 'devices'
  canAnalyse: boolean
  canDevices: boolean
}>()

const { t } = useI18n({ useScope: 'global' })

/* ---- 登录分析 ---- */
const analysisDays = ref(7)
const analysis = ref<Awaited<ReturnType<typeof logLoginAnalysis>> | null>(null)
const analysisLoading = ref(false)
const trendRef = ref<HTMLElement>()

/* ---- 设备 / 风险分析 ---- */
const deviceAnalysis = ref<Awaited<ReturnType<typeof logDeviceAnalysis>> | null>(null)
const deviceLoading = ref(false)
let deviceSeq = 0

const deviceCards = computed(() => {
  const s = deviceAnalysis.value?.summary
  if (!s) {
    return []
  }
  return [
    { label: t('cccms.log.deviceTotal'), value: String(s.total), tone: '' },
    { label: t('cccms.log.deviceUsers'), value: String(s.users), tone: '' },
    { label: t('cccms.log.deviceCountLabel'), value: String(s.devices), tone: '' },
    { label: t('cccms.log.deviceCountries'), value: String(s.countries), tone: '' },
    { label: t('cccms.log.deviceProxyCount'), value: String(s.proxy), tone: s.proxy > 0 ? 'is-danger' : '' },
  ]
})

async function loadDevices(): Promise<void> {
  if (!props.canDevices) {
    return
  }
  const seq = ++deviceSeq
  deviceLoading.value = true
  try {
    const result = await logDeviceAnalysis({ days: analysisDays.value })
    if (seq !== deviceSeq) {
      return
    }
    deviceAnalysis.value = result
  } finally {
    if (seq === deviceSeq) {
      deviceLoading.value = false
    }
  }
}

const analysisCards = computed(() => {
  const s = analysis.value?.summary
  if (!s) {
    return []
  }

  return [
    { label: t('cccms.log.analysisTotal'), value: String(s.total), tone: '' },
    { label: t('cccms.log.analysisSuccess'), value: String(s.success), tone: 'is-ok' },
    { label: t('cccms.log.analysisFailed'), value: String(s.failed), tone: s.failed > 0 ? 'is-danger' : '' },
    { label: t('cccms.log.analysisFailRate'), value: s.fail_rate + '%', tone: s.fail_rate > 0 ? 'is-danger' : '' },
    { label: t('cccms.log.analysisFailUsers'), value: String(s.users), tone: '' },
    { label: t('cccms.log.analysisFailIps'), value: String(s.ips), tone: '' },
  ]
})

// 请求序号：切 tab 与改天数并发触发时，先发后至的旧结果不能覆盖新结果
let analysisSeq = 0

async function loadAnalysis(): Promise<void> {
  if (!props.canAnalyse) {
    return
  }

  const seq = ++analysisSeq
  analysisLoading.value = true
  try {
    const result = await logLoginAnalysis({ days: analysisDays.value })
    if (seq !== analysisSeq) {
      return
    }
    analysis.value = result
    await nextTick()
    renderAll()
  } finally {
    if (seq === analysisSeq) {
      analysisLoading.value = false
    }
  }
}

/**
 * 趋势图交给 useECharts：容器尺寸变化（侧栏折叠、切 tab 后容器从隐藏变可见）、
 * 明暗/语言切换的重绘、卸载销毁都由封装处理。
 * 主题色 / 文字色仍从 CSS 变量读取，与全局主题保持一致。
 */
const { renderAll } = useECharts({
  trend: {
    el: trendRef,
    build: () => {
      if (!analysis.value) {
        return null
      }
      const primary = cssVar('--art-primary', '#2b6cff')
      const danger = cssVar('--art-danger', '#e34d59')
      const line = cssVar('--art-card-border', '#e9edf5')
      const sub = cssVar('--art-sub', '#5b6474')

      const hourly = analysis.value.range.granularity === 'hour'
      // 小时粒度只展示「时:分」，天粒度展示「月-日」，否则 X 轴会被年份挤满
      const labels = analysis.value.trend.map((item) =>
        hourly ? item.bucket.slice(11, 16) : item.bucket.slice(5, 10),
      )

      return {
        grid: { left: 6, right: 18, top: 32, bottom: 4, containLabel: true },
        tooltip: { trigger: 'axis' },
        legend: { top: 0, right: 0, textStyle: { color: sub } },
        xAxis: {
          type: 'category',
          boundaryGap: false,
          data: labels,
          axisLine: { lineStyle: { color: line } },
          axisTick: { show: false },
          axisLabel: { color: sub },
        },
        yAxis: {
          type: 'value',
          minInterval: 1,
          splitLine: { lineStyle: { color: line, type: 'dashed' } },
          axisLabel: { color: sub },
        },
        series: [
          {
            name: t('cccms.log.analysisTrendSuccess'),
            type: 'line',
            smooth: true,
            symbol: 'circle',
            symbolSize: 6,
            data: analysis.value.trend.map((item) => item.success),
            itemStyle: { color: primary },
            lineStyle: { width: 2, color: primary },
          },
          {
            name: t('cccms.log.analysisTrendFailed'),
            type: 'line',
            smooth: true,
            symbol: 'circle',
            symbolSize: 6,
            data: analysis.value.trend.map((item) => item.failed),
            itemStyle: { color: danger },
            lineStyle: { width: 2, color: danger },
          },
        ],
      }
    },
  },
})

// 首次切到分析页才请求（省掉无谓的聚合查询）
watch(
  () => props.tab,
  (tab) => {
    if (tab === 'login' && analysis.value === null) {
      void loadAnalysis()
    }
    if (tab === 'devices' && deviceAnalysis.value === null) {
      void loadDevices()
    }
  },
)
watch(analysisDays, () => {
  if (props.tab === 'login') {
    void loadAnalysis()
  }
  if (props.tab === 'devices') {
    void loadDevices()
  }
})
</script>

<template>
    <!-- 登录安全分析（P2-13）：失败趋势 / TOP 账号 / TOP IP / 异地登录 -->
    <div v-if="props.canAnalyse && props.tab === 'login'" v-loading="analysisLoading" class="login-analysis">
      <div class="analysis-bar">
        <el-radio-group v-model="analysisDays" size="small">
          <el-radio-button :value="7">{{ t('cccms.log.analysisRange7') }}</el-radio-button>
          <el-radio-button :value="30">{{ t('cccms.log.analysisRange30') }}</el-radio-button>
          <el-radio-button :value="90">{{ t('cccms.log.analysisRange90') }}</el-radio-button>
        </el-radio-group>
        <el-button size="small" @click="loadAnalysis"
          ><template #icon><i class="ri-refresh-line" /></template>{{ t('cccms.log.analysisRefresh') }}</el-button
        >
      </div>

      <template v-if="analysis">
        <div class="analysis-cards">
          <div v-for="card in analysisCards" :key="card.label" class="analysis-card">
            <div class="analysis-card-value" :class="card.tone">{{ card.value }}</div>
            <div class="analysis-card-label">{{ card.label }}</div>
          </div>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.analysisTrend') }}</div>
          <div ref="trendRef" class="analysis-chart" />
        </div>

        <div class="analysis-grid">
          <div class="analysis-panel">
            <div class="analysis-panel-title">{{ t('cccms.log.analysisTopUsers') }}</div>
            <el-empty
              v-if="analysis.top_users.length === 0"
              :description="t('cccms.log.analysisEmpty')"
              :image-size="60"
            />
            <el-table v-else :data="analysis.top_users" size="small" :show-header="false">
              <el-table-column prop="username" />
              <el-table-column prop="count" width="80" align="right" />
            </el-table>
          </div>

          <div class="analysis-panel">
            <div class="analysis-panel-title">{{ t('cccms.log.analysisTopIps') }}</div>
            <el-empty
              v-if="analysis.top_ips.length === 0"
              :description="t('cccms.log.analysisEmpty')"
              :image-size="60"
            />
            <el-table v-else :data="analysis.top_ips" size="small" :show-header="false">
              <el-table-column prop="ip" />
              <el-table-column prop="count" width="80" align="right" />
            </el-table>
          </div>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.analysisIpChanges') }}</div>
          <el-empty
            v-if="analysis.ip_changes.length === 0"
            :description="t('cccms.log.analysisNoChange')"
            :image-size="60"
          />
          <el-table v-else :data="analysis.ip_changes" size="small">
            <el-table-column prop="username" :label="t('cccms.log.username')" width="160" />
            <el-table-column prop="from_ip" :label="t('cccms.log.analysisFromIp')" width="160" />
            <el-table-column prop="to_ip" :label="t('cccms.log.analysisToIp')" width="160" />
            <el-table-column prop="time" :label="t('cccms.log.analysisTime')" />
          </el-table>
        </div>

        <div class="analysis-hint">{{ t('cccms.log.analysisHint') }}</div>
      </template>
    </div>

    <!-- 设备 / 风险分析：设备交换 / 跨国跳跃 / 机房代理出口（借鉴 who.1ms.dog 的匿名计数，改为租户维度） -->
    <div v-if="props.canDevices && props.tab === 'devices'" v-loading="deviceLoading" class="login-analysis">
      <div class="analysis-bar">
        <el-radio-group v-model="analysisDays" size="small">
          <el-radio-button :value="7">{{ t('cccms.log.analysisRange7') }}</el-radio-button>
          <el-radio-button :value="30">{{ t('cccms.log.analysisRange30') }}</el-radio-button>
          <el-radio-button :value="90">{{ t('cccms.log.analysisRange90') }}</el-radio-button>
        </el-radio-group>
        <el-button size="small" @click="loadDevices"
          ><template #icon><i class="ri-refresh-line" /></template>{{ t('cccms.log.analysisRefresh') }}</el-button
        >
      </div>

      <template v-if="deviceAnalysis">
        <div class="analysis-cards">
          <div v-for="card in deviceCards" :key="card.label" class="analysis-card">
            <div class="analysis-card-value" :class="card.tone">{{ card.value }}</div>
            <div class="analysis-card-label">{{ card.label }}</div>
          </div>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.deviceRiskDist') }}</div>
          <div class="risk-dist">
            <el-tag type="success" effect="light" size="large"
              >{{ t('cccms.log.riskOk') }} · {{ deviceAnalysis.summary.normal }}</el-tag
            >
            <el-tag type="warning" effect="light" size="large"
              >{{ t('cccms.log.riskWarn') }} · {{ deviceAnalysis.summary.warn }}</el-tag
            >
            <el-tag type="danger" effect="light" size="large"
              >{{ t('cccms.log.riskHigh') }} · {{ deviceAnalysis.summary.high_risk }}</el-tag
            >
          </div>
        </div>

        <div class="analysis-grid">
          <div class="analysis-panel">
            <div class="analysis-panel-title">{{ t('cccms.log.deviceSwaps') }}</div>
            <el-empty
              v-if="deviceAnalysis.device_swaps.length === 0"
              :description="t('cccms.log.deviceNoSwap')"
              :image-size="60"
            />
            <el-table v-else :data="deviceAnalysis.device_swaps" size="small" :show-header="false">
              <el-table-column prop="username" />
              <el-table-column width="100" align="right">
                <template #default="{ row }">{{ t('cccms.log.deviceCount', { count: row.device_count }) }}</template>
              </el-table-column>
            </el-table>
          </div>

          <div class="analysis-panel">
            <div class="analysis-panel-title">{{ t('cccms.log.deviceCountryJumps') }}</div>
            <el-empty
              v-if="deviceAnalysis.country_jumps.length === 0"
              :description="t('cccms.log.deviceNoJump')"
              :image-size="60"
            />
            <el-table v-else :data="deviceAnalysis.country_jumps" size="small" :show-header="false">
              <el-table-column prop="username" />
              <el-table-column width="100" align="right">
                <template #default="{ row }">{{
                  t('cccms.log.deviceCountryCount', { count: row.country_count })
                }}</template>
              </el-table-column>
            </el-table>
          </div>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.deviceTopDevices') }}</div>
          <el-empty
            v-if="deviceAnalysis.top_devices.length === 0"
            :description="t('cccms.log.deviceNoData')"
            :image-size="60"
          />
          <el-table v-else :data="deviceAnalysis.top_devices" size="small">
            <el-table-column prop="device_fp" :label="t('cccms.log.deviceFp')" width="170" show-overflow-tooltip />
            <el-table-column prop="user_count" :label="t('cccms.log.deviceUsersCol')" width="80" align="right" />
            <el-table-column prop="log_count" :label="t('cccms.log.deviceLogCount')" width="80" align="right" />
            <el-table-column prop="country" :label="t('cccms.log.countryIp')" width="100" />
            <el-table-column :label="t('cccms.log.riskLevel')" width="100">
              <template #default="{ row }">
                <el-tag :type="riskTagTone(row.risk_level)" effect="light" size="small">{{
                  t(riskKeyOf(row.risk_level))
                }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="last_time" :label="t('cccms.log.deviceLastTime')" min-width="150" />
          </el-table>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.deviceCountryDist') }}</div>
          <el-empty
            v-if="deviceAnalysis.country_dist.length === 0"
            :description="t('cccms.log.deviceNoData')"
            :image-size="60"
          />
          <el-table v-else :data="deviceAnalysis.country_dist" size="small">
            <el-table-column prop="country" :label="t('cccms.log.countryIp')" />
            <el-table-column prop="count" :label="t('cccms.log.deviceLogCount')" width="100" align="right" />
            <el-table-column prop="users" :label="t('cccms.log.deviceUsersCol')" width="100" align="right" />
            <el-table-column prop="high" :label="t('cccms.log.riskHigh')" width="100" align="right" />
          </el-table>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.deviceProxyUsers') }}</div>
          <el-empty
            v-if="deviceAnalysis.proxy_users.length === 0"
            :description="t('cccms.log.deviceNoProxy')"
            :image-size="60"
          />
          <el-table v-else :data="deviceAnalysis.proxy_users" size="small" :show-header="false">
            <el-table-column prop="username" />
            <el-table-column prop="count" width="120" align="right" />
          </el-table>
        </div>

        <div class="analysis-panel">
          <div class="analysis-panel-title">{{ t('cccms.log.deviceRecentRisk') }}</div>
          <el-empty
            v-if="deviceAnalysis.recent_risk.length === 0"
            :description="t('cccms.log.deviceNoData')"
            :image-size="60"
          />
          <el-table v-else :data="deviceAnalysis.recent_risk" size="small">
            <el-table-column prop="create_time" :label="t('cccms.log.deviceLastTime')" width="170" />
            <el-table-column prop="username" :label="t('cccms.log.username')" width="140" />
            <el-table-column prop="ip" label="IP" width="140" />
            <el-table-column prop="country_ip" :label="t('cccms.log.countryIp')" width="100" />
            <el-table-column prop="path" :label="t('cccms.log.path')" min-width="180" show-overflow-tooltip />
          </el-table>
        </div>

        <div class="analysis-hint">{{ t('cccms.log.deviceHint') }}</div>
      </template>
    </div>
</template>

<style scoped>
.login-analysis {
  flex: 1;
  min-height: 0;
  padding-right: 2px;
  overflow: auto;
}

.analysis-bar {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.analysis-cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: 12px;
  margin-bottom: 12px;
}

.analysis-card {
  padding: 14px 16px;
  background: var(--art-card-bg);
  border: 1px solid var(--art-card-border);
  border-radius: var(--art-radius);
}

.analysis-card-value {
  font-size: 22px;
  font-weight: 600;
  line-height: 1.2;
  color: var(--art-main);
}

.analysis-card-value.is-ok {
  color: var(--art-success);
}

.analysis-card-value.is-danger {
  color: var(--art-danger);
}

.analysis-card-label {
  margin-top: 4px;
  font-size: 12px;
  color: var(--art-muted);
}

.analysis-panel {
  padding: 14px 16px;
  margin-bottom: 12px;
  background: var(--art-card-bg);
  border: 1px solid var(--art-card-border);
  border-radius: var(--art-radius);
}

.analysis-panel-title {
  margin-bottom: 10px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
}

/* 分析趋势图：高度按视口算，避免大屏留白 / 小屏挤压下方明细 */
.analysis-chart {
  height: clamp(200px, 26vh, 320px);
}

/*
 * 下界 320px 在 375px 屏上（再扣掉内容区留白）正好超出可用宽度，
 * grid 会拒绝缩到 320 以下、把页面撑出横向滚动；降到 260px 让它自然变单列。
 */
.analysis-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 12px;
}

.analysis-hint {
  padding-bottom: 4px;
  font-size: 12px;
  color: var(--art-muted);
}

/* 设备分析里的风险分布标签行 */
.risk-dist {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}
</style>
