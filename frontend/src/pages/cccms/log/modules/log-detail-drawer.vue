<script setup lang="ts">
defineOptions({ name: 'LogDetailDrawer' })

import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import ArtDescriptions, { type DescriptionItem } from '@/components/core/ArtDescriptions.vue'
import type { LogRow } from '@/api/log'
import { pretty, riskKeyOf, statusTag, uaBrowserOf, uaOsOf } from './log-format'

/**
 * 日志详情抽屉。
 *
 * 从 `index.vue`（原 2258 行）里整块搬出来的：详情 + 人群画像是**纯展示**，
 * 只依赖一行 `row`，不碰列表的查询 / 翻页 / 选择状态。
 * 抽屉的开合与补拉全文仍由页面负责（`openDetail()` 要先列表行兜底、再按 id 补拉），
 * 这里只收 `visible` / `loading` / `row` 三个入参，事件往外抛。
 */
const props = defineProps<{
  row: LogRow | null
  loading: boolean
}>()

const visible = defineModel<boolean>('visible', { required: true })

const emit = defineEmits<{
  'open-action': [id: string]
  'open-session': [id: string]
}>()

const { t } = useI18n({ useScope: 'global' })

/** 模板里直接写 `props.row` 太啰嗦（且 `v-if` / 插槽里到处都是），包一层 */
const row = computed(() => props.row)

/**
 * 详情抽屉的字段。
 *
 * 空值统一由 `ArtDescriptions` 兜底成「—」；`message` 只在有内容时出现（`hidden` 不占位），
 * 结果 / 状态码 / 两个可跳转的 ID 保留原自定义渲染（`value-<key>` 插槽）。
 */
const detailItems = computed<DescriptionItem[]>(() => {
  const data = row.value
  if (!data) {
    return []
  }

  return [
    { key: 'status', label: t('cccms.log.result'), value: data.status },
    { key: 'title', label: t('cccms.log.actionName'), value: data.title },
    { key: 'node', label: t('cccms.log.node'), value: data.node },
    { key: 'username', label: t('cccms.log.username'), value: data.username },
    { key: 'time', label: t('cccms.log.time'), value: data.create_time },
    { key: 'request', label: t('cccms.log.request'), value: `${data.method} ${data.path}` },
    { key: 'statusCode', label: t('cccms.log.statusCode'), value: data.status_code },
    { key: 'ip', label: 'IP', value: data.ip },
    { key: 'cost', label: t('cccms.log.cost'), value: `${data.cost ?? 0} ms` },
    { key: 'requestId', label: t('cccms.log.requestId'), value: data.trace_id },
    { key: 'actionId', label: t('cccms.log.actionId'), value: data.action_id, span: 2 },
    { key: 'sessionId', label: t('cccms.log.sessionId'), value: data.session_id, span: 2 },
    { key: 'message', label: t('cccms.log.message'), value: data.message, span: 2, hidden: !data.message },
    { key: 'ua', label: 'User-Agent', value: data.ua, span: 2 },
  ]
})

/** 人群画像原始明细（client JSON 里的 detail / geo 段） */
const personaRaw = computed<Record<string, unknown>>(() => {
  const c = row.value?.client
  if (c && c.client && typeof c.client === 'object') {
    const d = (c.client as Record<string, unknown>).detail
    return d && typeof d === 'object' ? (d as Record<string, unknown>) : {}
  }

  return {}
})

/** 人群画像文案（后端生成的自然语言段落） */
const personaText = computed<string>(() => {
  const c = row.value?.client
  if (c && c.client && typeof c.client === 'object') {
    const s = (c.client as Record<string, unknown>).summary
    if (typeof s === 'string' && s !== '') {
      return s
    }
  }

  return ''
})

interface PersonaChip {
  label: string
  tone: 'success' | 'warning' | 'danger' | 'info'
  /** 标签前的图标（remixicon class） */
  icon: string
}

/** 人群画像特征标签（深浅色、触控、自动化、代理、风险…） */
const personaChips = computed<PersonaChip[]>(() => {
  const chips: PersonaChip[] = []
  const c = row.value?.client
  const raw = personaRaw.value

  if (c) {
    if (Number(c.risk_level) === 2) {
      chips.push({ label: t('cccms.log.riskHigh'), tone: 'danger', icon: 'ri-error-warning-line' })
    } else if (Number(c.risk_level) === 1) {
      chips.push({ label: t('cccms.log.riskWarn'), tone: 'warning', icon: 'ri-alert-line' })
    }
    if (c.proxy_flag) {
      chips.push({ label: t('cccms.log.chipProxy'), tone: 'danger', icon: 'ri-router-line' })
    }
  } else if (Number(row.value?.risk_level ?? 0) === 2) {
    chips.push({ label: t('cccms.log.riskHigh'), tone: 'danger', icon: 'ri-error-warning-line' })
  }

  if (raw.color_scheme === 'dark') {
    chips.push({ label: t('cccms.log.chipDark'), tone: 'info', icon: 'ri-moon-line' })
  } else if (raw.color_scheme === 'light') {
    chips.push({ label: t('cccms.log.chipLight'), tone: 'info', icon: 'ri-sun-line' })
  }
  if (Number(raw.touch ?? 0) > 0) {
    chips.push({ label: t('cccms.log.chipTouch'), tone: 'info', icon: 'ri-smartphone-line' })
  }
  if (raw.webdriver === true) {
    chips.push({ label: t('cccms.log.chipAutomation'), tone: 'danger', icon: 'ri-robot-line' })
  }

  return chips
})

/** 画像分组里的一行：标签 + 值 */
interface PersonaFact {
  key: string
  label: string
  value: string
  /** 长文本（显卡 / 指纹 / UA）：标签换行到值上方，不挤在两列里 */
  wide?: boolean
  /** 等宽字体（指纹 / UA 这类机器标识） */
  mono?: boolean
  /** 值需要语义色强调（代理出口、自动化、高风险的「是」） */
  tone?: 'danger' | 'warning' | 'success'
}

/** 画像分组：按「环境 / 硬件 / 网络」切开，避免 20 行键值表糊成一片 */
interface PersonaGroup {
  key: string
  title: string
  icon: string
  facts: PersonaFact[]
}

/** 统一的空值兜底：画像字段大面积缺失，逐处写 `|| '—'` 既啰嗦又容易漏 */
function personaFact(key: string, label: string, value: unknown, extra?: Partial<PersonaFact>): PersonaFact {
  const text = value === null || value === undefined ? '' : String(value).trim()

  return { key, label, value: text === '' ? '—' : text, ...extra }
}

/** 设备画像：优先用会话级完整画像，缺失时退回 sys_log 上的精简维度 */
const personaGroups = computed<PersonaGroup[]>(() => {
  const data = row.value
  if (!data) {
    return []
  }

  const c = data.client

  // 没采集到画像：用 sys_log 上的国家/风险 + UA 解析兜底，至少能看出这是什么客户端
  if (!c) {
    const ua = data.ua || ''

    return [
      {
        key: 'basic',
        title: t('cccms.log.personaBasic'),
        icon: 'ri-information-line',
        facts: [
          personaFact('device_fp', t('cccms.log.deviceFp'), data.device_fp, { wide: true, mono: true }),
          personaFact('country_ip', t('cccms.log.countryIp'), data.country_ip),
          personaFact('risk_level', t('cccms.log.riskLevel'), t(riskKeyOf(data.risk_level)), {
            tone: Number(data.risk_level ?? 0) > 0 ? 'danger' : undefined,
          }),
          personaFact('os', t('cccms.log.deviceOs'), uaOsOf(ua)),
          personaFact('browser', t('cccms.log.deviceBrowser'), uaBrowserOf(ua)),
          personaFact('ip', 'IP', data.ip),
          personaFact('ua', 'User-Agent', ua, { wide: true, mono: true }),
        ],
      },
    ]
  }

  const json = (c.client && typeof c.client === 'object' ? c.client : {}) as Record<string, unknown>
  const d = (json.detail && typeof json.detail === 'object' ? json.detail : {}) as Record<string, unknown>
  const g = (json.geo && typeof json.geo === 'object' ? json.geo : {}) as Record<string, unknown>
  const region = [String(g.province ?? ''), String(g.city ?? '')].filter(Boolean).join(' ')
  const ua = c.ua || data.ua || ''
  const automated = d.webdriver === true

  return [
    {
      key: 'display',
      title: t('cccms.log.personaDisplay'),
      icon: 'ri-window-line',
      facts: [
        personaFact('os', t('cccms.log.deviceOs'), uaOsOf(ua)),
        personaFact('browser', t('cccms.log.deviceBrowser'), uaBrowserOf(ua)),
        personaFact('screen', t('cccms.log.deviceScreen'), c.screen),
        personaFact('dpr', t('cccms.log.deviceDpr'), d.dpr),
        personaFact('color_depth', t('cccms.log.deviceColorDepth'), d.color_depth),
        personaFact(
          'color_scheme',
          t('cccms.log.deviceColorScheme'),
          d.color_scheme === 'dark'
            ? t('cccms.log.chipDark')
            : d.color_scheme === 'light'
              ? t('cccms.log.chipLight')
              : '',
        ),
        personaFact('touch', t('cccms.log.deviceTouch'), d.touch),
        personaFact('lang', t('cccms.log.deviceLang'), c.lang),
      ],
    },
    {
      key: 'hardware',
      title: t('cccms.log.personaHardware'),
      icon: 'ri-cpu-line',
      facts: [
        personaFact('gpu', t('cccms.log.deviceGpu'), c.gpu, { wide: true }),
        personaFact('cores', t('cccms.log.deviceCores'), c.hardware_concurrency),
        personaFact('memory', t('cccms.log.deviceMemory'), d.device_memory ? `${d.device_memory} GB` : ''),
        personaFact('webdriver', t('cccms.log.deviceWebdriver'), automated ? t('cccms.log.yes') : t('cccms.log.no'), {
          tone: automated ? 'danger' : undefined,
        }),
        personaFact('device_fp', t('cccms.log.deviceFp'), c.device_fp, { wide: true, mono: true }),
      ],
    },
    {
      key: 'network',
      title: t('cccms.log.personaNetwork'),
      icon: 'ri-global-line',
      facts: [
        personaFact('country', t('cccms.log.countryIp'), c.country),
        personaFact('region', t('cccms.log.deviceRegion'), region),
        personaFact('isp', t('cccms.log.deviceIsp'), c.isp),
        personaFact('tz_client', t('cccms.log.deviceTzClient'), c.tz_client),
        personaFact('tz_ip', t('cccms.log.deviceTzIp'), c.tz_ip),
        personaFact('proxy', t('cccms.log.deviceProxy'), c.proxy_flag ? t('cccms.log.yes') : t('cccms.log.no'), {
          tone: c.proxy_flag ? 'danger' : undefined,
        }),
      ],
    },
  ]
})
</script>

<template>
  <!-- resizable：请求参数 / 返回体是长 JSON，宽屏下常需要再拉宽才看得清 -->
  <el-drawer v-model="visible" :title="t('cccms.log.detailTitle')" size="47vw" resizable>
    <div v-loading="loading" class="detail-body">
      <template v-if="row">
        <ArtDescriptions :items="detailItems" :column="2" size="small" border empty-text="—">
          <template #value-status="{ value }">
            <el-tag :type="value === 1 ? 'success' : 'danger'" effect="light" size="small">
              {{ value === 1 ? t('cccms.log.success') : t('cccms.log.failed') }}
            </el-tag>
          </template>
          <template #value-statusCode="{ value }">
            <el-tag :type="statusTag(row.status_code)" effect="light" size="small">{{ value }}</el-tag>
          </template>
          <template #value-requestId="{ value }">
            <span class="log-trace">{{ value }}</span>
          </template>
          <template #value-actionId="{ value }">
            <span class="log-trace">{{ value }}</span>
            <el-button
              v-if="value"
              v-auth="'cccms:log:action'"
              link
              type="primary"
              class="log-trace-btn"
              @click="emit('open-action', String(value))"
            >
              {{ t('cccms.log.viewAction') }}
            </el-button>
          </template>
          <template #value-sessionId="{ value }">
            <span class="log-trace">{{ value }}</span>
            <el-button
              v-if="value"
              v-auth="'cccms:log:session'"
              link
              type="primary"
              class="log-trace-btn"
              @click="emit('open-session', String(value))"
            >
              {{ t('cccms.log.viewSession') }}
            </el-button>
          </template>
        </ArtDescriptions>

        <!-- 人群画像：借鉴 who.1ms.dog 的「网站眼里的你」。始终展示；无采集数据时给出原因 + 兜底字段 -->
        <div class="log-block persona-block">
          <div class="persona-head">
            <div class="persona-title">
              <i class="ri-fingerprint-line" />
              <span>{{ t('cccms.log.personaTitle') }}</span>
            </div>
            <div v-if="personaChips.length" class="persona-chips">
              <span v-for="chip in personaChips" :key="chip.label" class="persona-chip" :class="`is-${chip.tone}`">
                <i :class="chip.icon" />{{ chip.label }}
              </span>
            </div>
          </div>

          <p v-if="row.client && personaText" class="persona-summary">{{ personaText }}</p>

          <el-alert
            v-if="!row.client"
            class="device-risk"
            type="info"
            :closable="false"
            show-icon
            :title="t('cccms.log.personaMissing')"
          />

          <div class="persona-groups">
            <section v-for="group in personaGroups" :key="group.key" class="persona-group">
              <div class="persona-group-title"><i :class="group.icon" />{{ group.title }}</div>
              <dl class="persona-list">
                <div
                  v-for="item in group.facts"
                  :key="item.key"
                  class="persona-item"
                  :class="{ 'is-wide': item.wide, 'is-mono': item.mono }"
                >
                  <dt>{{ item.label }}</dt>
                  <dd :class="item.tone ? `is-${item.tone}` : ''">{{ item.value }}</dd>
                </div>
              </dl>
            </section>
          </div>
        </div>

        <div class="log-block">
          <div class="log-block-title">{{ t('cccms.log.params') }}</div>
          <pre class="log-pre">{{ pretty(row.params) }}</pre>
        </div>

        <div class="log-block">
          <div class="log-block-title">{{ t('cccms.log.response') }}</div>
          <pre class="log-pre">{{ pretty(row.result) }}</pre>
        </div>
      </template>
    </div>
  </el-drawer>
</template>

<style scoped>
/*
 * 这些样式随模板一起搬出来（scoped 样式不会作用于子组件 DOM，留在页面里等于失效）。
 * `.log-block` / `.log-pre` / `.log-trace` 在页面里还有别的使用者（链路、会话抽屉、表格列），
 * 所以页面保留一份，这里也保留一份 —— 两处规则必须一致，改的时候一起改。
 */
.detail-body {
  min-height: 200px;
}

.log-trace {
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  user-select: all;
}

.log-trace-btn {
  margin-left: 8px;
}

.device-risk {
  margin-bottom: 10px;
}

/*
 * 人群画像：一块独立面板，内部按「环境 / 硬件 / 网络」分卡片。
 * 原先是一张 20 行的两列带边框表格 + 一排同尺寸 el-tag —— 信息密度高却没有层级，
 * 而且和上下的 ArtDescriptions 长得一模一样，整屏都在重复同一种表。
 */
.persona-block {
  padding: 14px 16px 16px;
  background: var(--art-hover-bg);
  border: 1px solid var(--art-card-border);
  border-radius: var(--art-radius);
}

.persona-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.persona-title {
  display: flex;
  gap: 6px;
  align-items: center;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
}

.persona-title i {
  font-size: 16px;
  color: var(--el-color-primary);
}

/* 特征标签：自定义胶囊而非 el-tag（带图标后左右留白不匀，尺寸也对不齐） */
.persona-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.persona-chip {
  display: inline-flex;
  gap: 4px;
  align-items: center;
  height: 22px;
  padding: 0 9px;
  font-size: 12px;
  line-height: 1;
  color: var(--art-sub);
  white-space: nowrap;
  background: var(--art-card-bg);
  border: 1px solid var(--art-card-border);
  border-radius: 999px;
}

.persona-chip i {
  font-size: 13px;
}

.persona-chip.is-danger {
  color: var(--el-color-danger);
  background: var(--el-color-danger-light-9);
  border-color: var(--el-color-danger-light-8);
}

.persona-chip.is-warning {
  color: var(--el-color-warning);
  background: var(--el-color-warning-light-9);
  border-color: var(--el-color-warning-light-8);
}

/* 自然语言描述：左侧一道竖线代替灰底块 —— 它是「结论」，不该和字段抢同样的块状外观 */
.persona-summary {
  padding-left: 10px;
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 1.75;
  color: var(--art-main);
  border-left: 2px solid var(--el-color-primary-light-5);
}

/* 下界取 196px：47vw 抽屉在 1366 屏上也能排满三组，窄屏自动回落成一列 */
.persona-groups {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(196px, 1fr));
  gap: 10px;
}

.persona-group {
  padding: 12px 14px;
  background: var(--art-card-bg);
  border: 1px solid var(--art-card-border);
  border-radius: calc(var(--art-radius) - 2px);
}

.persona-group-title {
  display: flex;
  gap: 6px;
  align-items: center;
  margin-bottom: 8px;
  font-size: 12px;
  font-weight: 600;
  color: var(--art-sub);
}

.persona-group-title i {
  font-size: 14px;
  color: var(--art-muted);
}

.persona-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin: 0;
}

/* 标签定宽、值左对齐成一列，扫读时不用在每个字段后重新找起点 */
.persona-item {
  display: grid;
  grid-template-columns: 72px minmax(0, 1fr);
  gap: 8px;
  align-items: baseline;
  font-size: 12px;
  line-height: 1.6;
}

.persona-item dt {
  color: var(--art-muted);
}

.persona-item dd {
  margin: 0;
  color: var(--art-main);
  overflow-wrap: anywhere;
}

/* 长文本：标签换到值上方并占满整行（显卡型号、指纹、UA 在两列里会被压成竖排） */
.persona-item.is-wide {
  grid-template-columns: minmax(0, 1fr);
  gap: 1px;
}

.persona-item.is-mono dd {
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  color: var(--art-sub);
  word-break: break-all;
}

.persona-item dd.is-danger {
  font-weight: 600;
  color: var(--art-danger);
}

.persona-item dd.is-warning {
  font-weight: 600;
  color: var(--el-color-warning);
}

.persona-item dd.is-success {
  font-weight: 600;
  color: var(--art-success);
}

.log-block {
  margin-top: 18px;
}

.log-block-title {
  padding-left: 8px;
  margin-bottom: 8px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
  border-left: 3px solid var(--el-color-primary);
}

.log-pre {
  max-height: 260px;
  padding: 12px;
  overflow: auto;
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  line-height: 1.6;
  white-space: pre-wrap;
  word-break: break-all;
  background: var(--art-hover-bg);
  border-radius: calc(var(--art-radius) - 2px);
}
</style>
