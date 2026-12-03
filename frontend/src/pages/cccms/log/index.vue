<template>
  <div class="art-fill">
    <!--
      标签页：操作日志 / 登录分析（后者需要 cccms:log:analysis，无权限时不渲染入口）。
      bar-only：只渲染切换条，内容由下面的 ArtTable / 分析面板各自跟随 activeTab 显示，
      这样表格的高度链与滚动仍归页面自己管，不会被 el-tabs 的内容区包一层。
    -->
    <ArtTabs v-if="canAnalyse || canDevices" v-model="activeTab" class="log-tabs" bar-only>
      <el-tab-pane :label="t('cccms.log.tabOperation')" name="operation" />
      <el-tab-pane v-if="canAnalyse" :label="t('cccms.log.tabLogin')" name="login" />
      <el-tab-pane v-if="canDevices" :label="t('cccms.log.tabDevices')" name="devices" />
    </ArtTabs>

    <ArtTable
      v-show="activeTab === 'operation'"
      :columns="columns"
      :data="list"
      :loading="loading"
      :total="total"
      storage-key="cccms:log:v2"
      selection
      v-model:page="page"
      v-model:limit="limit"
      @refresh="load"
      @page-change="onPageChange"
      @size-change="onLimitChange"
      @selection-change="onSelectionChange"
    >
      <template #toolbar>
        <el-button
          v-auth="'cccms:log:delete'"
          type="danger"
          plain
          :disabled="selection.length === 0"
          @click="onBatchDelete"
          ><template #icon><i class="ri-delete-bin-line" /></template>
          {{
            selection.length
              ? t('cccms.log.deleteSelectedCount', { count: selection.length })
              : t('cccms.log.deleteSelected')
          }}
        </el-button>
      </template>

      <template #toolbar-right>
        <!-- 打印当前页：克隆到独立 iframe，暗色主题与固定侧栏不会带进纸面 -->
        <el-button :title="t('cccms.log.printTip')" @click="onPrint"
          ><template #icon><i class="ri-printer-line" /></template> {{ t('cccms.log.print') }}
        </el-button>
        <el-button v-auth="'cccms:log:export'" @click="onExport"
          ><template #icon><i class="ri-download-2-line" /></template> {{ t('core.common.export') }}
        </el-button>
      </template>

      <!-- 语义化操作：注解标题 + 权限节点 + 结果说明（登录失败原因等） -->
      <template #action_name="{ row }">
        <div class="log-title">{{ row.title || '—' }}</div>
        <div v-if="row.node" class="log-node">{{ row.node }}</div>
        <div v-if="row.message" class="log-msg" :class="row.status === 1 ? 'is-ok' : 'is-danger'">
          {{ row.message }}
        </div>
      </template>

      <!-- 操作人：用户名 + IP（IP 的模糊搜索在顶部搜索区） -->
      <template #operator="{ row }">
        <div>{{ row.username || '—' }}</div>
        <div v-if="row.ip" class="log-sub">{{ row.ip }}</div>
      </template>

      <!-- 请求：方法（彩色等宽文字，可点按方法筛选）+ 路径（单行省略，悬停看全路径） -->
      <template #request="{ row }">
        <div class="log-request">
          <span
            class="log-method"
            :class="[methodTone(row.method), { 'is-active': query.method === row.method }]"
            :title="t('cccms.log.clickToFilter')"
            @click.stop="filterByMethod(row.method)"
          >
            {{ row.method }}
          </span>
          <span class="log-path" :title="row.path">{{ row.path }}</span>
        </div>
      </template>

      <!-- 结果：状态码（彩色，主）+ 成功/失败（默认色，次）；状态文字可点按结果筛选（再点取消） -->
      <template #result="{ row }">
        <div class="log-result">
          <span class="log-code" :class="statusTone(row.status_code)">{{ row.status_code }}</span>
          <span
            class="log-status"
            :class="{ 'is-active': String(row.status) === query.status }"
            :title="t('cccms.log.clickToFilter')"
            @click.stop="filterByStatus(row.status)"
          >
            {{ row.status === 1 ? t('cccms.log.success') : t('cccms.log.failed') }}
          </span>
        </div>
      </template>

      <!-- 追踪：操作ID（本次操作链路）+ 会话ID（页面会话轨迹），行首标注字段，无权限时只展示 -->
      <template #trace="{ row }">
        <div class="log-trace-line">
          <span class="log-trace-tag">{{ t('cccms.log.actionId') }}</span>
          <el-button
            v-if="row.action_id && canAction"
            link
            type="primary"
            class="log-trace-id"
            @click="openAction(row.action_id)"
          >
            {{ row.action_id }}
          </el-button>
          <span v-else-if="row.action_id" class="log-trace log-trace-id">{{ row.action_id }}</span>
          <span v-else>—</span>
        </div>
        <div v-if="row.session_id" class="log-trace-line">
          <span class="log-trace-tag">{{ t('cccms.log.sessionId') }}</span>
          <el-button v-if="canSession" link type="primary" class="log-trace-id" @click="openSession(row.session_id)">
            {{ row.session_id }}
          </el-button>
          <span v-else class="log-trace log-trace-id">{{ row.session_id }}</span>
        </div>
      </template>

      <!-- 操作列只保留详情 / 删除：操作ID 与 会话ID 已并进「追踪」列 -->
      <template #action="{ row }">
        <el-button link type="primary" @click="openDetail(row)">{{ t('cccms.log.detail') }}</el-button>
        <el-button v-auth="'cccms:log:delete'" link type="danger" @click="onDeleteOne(row.id)">
          {{ t('core.common.delete') }}
        </el-button>
      </template>
    </ArtTable>

    <LogAnalysisPanel :tab="activeTab" :can-analyse="canAnalyse" :can-devices="canDevices" />

    <LogDetailDrawer
      v-model:visible="detailVisible"
      :row="current"
      :loading="detailLoading"
      @open-action="openAction"
      @open-session="openSession"
    />

    <!-- 链路视图：同一次用户操作的全部记录按时间升序 -->
    <LogActionDrawer
      ref="actionDrawer"
      v-model:visible="actionVisible"
      :can-session="canSession"
      @open-session="openSession"
    />

    <!-- 会话轨迹（审计视角）：一次页面会话内的操作按时间串联，操作内再展开请求 -->
    <LogSessionDrawer
      ref="sessionDrawer"
      v-model:visible="sessionVisible"
      :can-action="canAction"
      @open-action="openAction"
    />
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:log' })

import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { confirmDanger } from '@/utils/confirm'
import ArtTable from '@/components/core/ArtTable.vue'
import ArtTabs from '@/components/core/ArtTabs.vue'
import { useTable } from '@/composables/useTable'
import { usePrint } from '@/composables/usePrint'
import { useUserStore } from '@/stores/user'
import {
  logDelete,
  logDetail,
  logExport,
  logList,
  type LogRow,
} from '@/api/log'
import { useExportTaskStore } from '@/stores/exportTask'
import type { ArtTableColumn } from '@/types/table'
import LogDetailDrawer from './modules/log-detail-drawer.vue'
import LogSessionDrawer from './modules/log-session-drawer.vue'
import LogActionDrawer from './modules/log-action-drawer.vue'
import LogAnalysisPanel from './modules/log-analysis-panel.vue'
import { methodTone, statusTone } from './modules/log-format'

const { t } = useI18n({ useScope: 'global' })

interface Query {
  username: string
  title: string
  path: string
  /** 请求 ID（单条记录） */
  trace_id: string
  /** 操作 ID（一次操作，多个请求） */
  action_id: string
  /** 会话 ID（一次页面会话） */
  session_id: string
  /** 结果 1 成功 / 0 失败，多选值以逗号串传递 */
  status: string
  /** 请求方法，多选值以逗号串传递 */
  method: string
  ip: string
  /** 请求参数关键字（模糊匹配，text 列全表扫，后端未给时间范围时默认只看最近 7 天） */
  params_like: string
  /** 返回结果关键字（同上） */
  result_like: string
  /** 设备指纹 */
  device_fp: string
  /** IP 地理国家 */
  country_ip: string
  /** 风险等级多选（值形如 `0,1,2`） */
  risk: string
  /** 操作时间范围（列头日期筛选写入） */
  start: string
  end: string
}

/** 请求方法枚举：接口日志里出现过的几种（GET 查询 / POST 新增 / PUT 更新 / DELETE 删除） */
const METHOD_OPTIONS = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'].map((method) => ({
  label: method,
  value: method,
}))

/** 表头文案走 i18n：用 computed 包住，切换语言时能实时重渲染 */
const columns = computed<ArtTableColumn[]>(() => [
  /*
   * 请求内容 / 返回结果：列默认隐藏（表格里不显示），只为顶部搜索区提供入口。
   * 放在数组最前，保证搜索区折叠时这两项也直接可见，不必点「展开」才找到。
   */
  {
    prop: 'params',
    label: t('cccms.log.paramsContent'),
    minWidth: 200,
    defaultShow: false,
    formatter: (row) => clip(row.params),
    filter: { type: 'text', queryKey: 'params_like', placeholder: t('cccms.log.keywordPlaceholder') },
  },
  {
    prop: 'result',
    label: t('cccms.log.responseContent'),
    minWidth: 200,
    defaultShow: false,
    formatter: (row) => clip(row.result),
    filter: { type: 'text', queryKey: 'result_like', placeholder: t('cccms.log.keywordPlaceholder') },
  },

  // 可见列：合并为 8 列（时间 / 操作 / 操作人 / 请求 / 结果 / 追踪 / 耗时 / 操作）
  // 耗时单独留一列：它是排障核心指标，需要列头排序入口（并入时间列就没有排序了）
  { prop: 'create_time', label: t('cccms.log.time'), width: 170, filter: { type: 'date' }, sortable: 'custom' },
  { prop: 'title', label: t('cccms.log.actionName'), minWidth: 200, slot: 'action_name', filter: { type: 'text' } },
  { prop: 'username', label: t('cccms.log.username'), width: 130, slot: 'operator', filter: { type: 'text' } },
  { prop: 'path', label: t('cccms.log.path'), minWidth: 240, slot: 'request', filter: { type: 'text' } },
  {
    prop: 'status',
    label: t('cccms.log.result'),
    // 两行结构：第一行 3 位状态码、第二行「成功/失败」（英文 Success 约 48px）
    width: 100,
    slot: 'result',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.log.success'), value: 1 },
        { label: t('cccms.log.failed'), value: 0 },
      ],
    },
  },
  { prop: 'action_id', label: t('cccms.log.trace'), width: 260, slot: 'trace', filter: { type: 'text' } },
  { prop: 'cost', label: t('cccms.log.costMs'), width: 110, align: 'right', sortable: 'custom' },
  // 操作列：详情 / 删除，中文约 94px
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 100,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
  },

  /*
   * 以下列默认隐藏：表格里已合并展示，这里只为顶部搜索区提供筛选入口。
   * ArtTable 的搜索项按「声明了 filter 的列」生成，与列是否可见无关。
   */
  { prop: 'id', label: 'ID', width: 76, defaultShow: false },
  {
    prop: 'method',
    label: t('cccms.log.method'),
    width: 90,
    defaultShow: false,
    filter: { type: 'enum', options: METHOD_OPTIONS },
  },
  { prop: 'ip', label: 'IP', width: 140, defaultShow: false, filter: { type: 'text' } },
  {
    prop: 'country_ip',
    label: t('cccms.log.countryIp'),
    width: 120,
    defaultShow: false,
    filter: { type: 'text' },
  },
  {
    prop: 'risk_level',
    label: t('cccms.log.riskLevel'),
    width: 120,
    defaultShow: false,
    filter: {
      type: 'enum',
      queryKey: 'risk',
      options: [
        { label: t('cccms.log.riskOk'), value: 0 },
        { label: t('cccms.log.riskWarn'), value: 1 },
        { label: t('cccms.log.riskHigh'), value: 2 },
      ],
    },
  },
  {
    prop: 'device_fp',
    label: t('cccms.log.deviceFp'),
    width: 160,
    defaultShow: false,
    filter: { type: 'text' },
  },
  { prop: 'session_id', label: t('cccms.log.sessionId'), width: 220, defaultShow: false, filter: { type: 'text' } },
  { prop: 'trace_id', label: t('cccms.log.requestId'), width: 220, defaultShow: false, filter: { type: 'text' } },
])

/** 隐藏列（参数 / 结果）在列设置里被打开时只显示摘要，避免整段 JSON 撑开表格 */
function clip(raw?: string): string {
  const text = String(raw ?? '')
  return text === '' ? '—' : text.length > 80 ? `${text.slice(0, 80)}…` : text
}

/**
 * 支持从报错弹窗直接跳进来：
 *   /log?action_id=xxx  看本次操作；
 *   /log?session_id=xxx 看本次会话轨迹；
 *   /log?trace_id=xxx   按请求 ID 过滤列表（单条记录）。
 */
const route = useRoute()
const initialTraceId = typeof route.query.trace_id === 'string' ? route.query.trace_id : ''
const initialActionId = typeof route.query.action_id === 'string' ? route.query.action_id : ''
const initialSessionId = typeof route.query.session_id === 'string' ? route.query.session_id : ''

const {
  list,
  loading,
  total,
  page,
  limit,
  query,
  selection,
  load,
  search,
  onPageChange,
  onLimitChange,
  onSelectionChange,
} = useTable<LogRow, Query>({
  api: logList,
  initialQuery: {
    username: '',
    title: '',
    path: '',
    trace_id: initialTraceId,
    action_id: initialActionId,
    session_id: initialSessionId,
    status: '',
    method: '',
    ip: '',
    params_like: '',
    result_like: '',
    device_fp: '',
    country_ip: '',
    risk: '',
    start: '',
    end: '',
  },
  pageSize: 15,
})

/* ---- 登录分析 / 设备分析 ---- */
const activeTab = ref<'operation' | 'login' | 'devices'>('operation')
const userStore = useUserStore()
const exportTaskStore = useExportTaskStore()
/** 没有分析权限时不渲染入口，避免「点进去 403」 */
const canAnalyse = computed(() => userStore.hasAuth('cccms:log:analysis'))
/** 设备 / 风险分析是独立权限节点 */
const canDevices = computed(() => userStore.hasAuth('cccms:log:devices'))

/* ---- 链路视图（一次操作） + 会话轨迹（审计） ---- */
/** 排障（操作链路）与审计（会话轨迹）是两个权限节点：无权限时不渲染入口，避免「点一下就 403」 */
const canAction = computed(() => userStore.hasAuth('cccms:log:action'))
const canSession = computed(() => userStore.hasAuth('cccms:log:session'))

const actionVisible = ref(false)
const actionDrawer = ref<InstanceType<typeof LogActionDrawer> | null>(null)

/**
 * 打开链路视图。
 *
 * 权限与「抽屉叠在一起会互相遮挡」留在页面：从详情 / 会话里点进来时先收起上层；
 * 拉取、截断提示、复制操作 ID、空态与失败态都在 `LogActionDrawer` 里。
 */
async function openAction(id: string): Promise<void> {
  if (!id) {
    return
  }
  if (!canAction.value) {
    ElMessage.warning(t('cccms.log.chainNoAuth'))
    return
  }

  detailVisible.value = false
  sessionVisible.value = false
  await actionDrawer.value?.open(id)
}

/**
 * 点请求方法标签：按该方法筛选，再点同一个则取消。
 * 写的是顶部搜索区同一份 query，提交后筛选项会同步高亮。
 */
function filterByMethod(method: string): void {
  if (!method) {
    return
  }
  query.method = query.method === method ? '' : method
  search()
}

/** 点结果标签：按成功/失败筛选，再点同一个则取消 */
function filterByStatus(status: number): void {
  const value = String(status)
  query.status = query.status === value ? '' : value
  search()
}

/* ---- 会话轨迹（审计视角） ---- */
const sessionVisible = ref(false)
const sessionDrawer = ref<InstanceType<typeof LogSessionDrawer> | null>(null)

/**
 * 打开会话轨迹。
 *
 * 「谁能看」（权限）与「同时只开一个」（关掉详情 / 链路）留在页面；
 * 拉取、游标翻页、按操作分组都在 `LogSessionDrawer` 里 —— 那些是抽屉自己的状态，
 * 页面每多存一份，就多一处要在关闭时清空的变量。
 */
async function openSession(id: string): Promise<void> {
  if (!id) {
    return
  }
  if (!canSession.value) {
    ElMessage.warning(t('cccms.log.chainNoAuth'))
    return
  }

  detailVisible.value = false
  actionVisible.value = false
  await sessionDrawer.value?.open(id)
}

onMounted(() => {
  // 带 action_id / session_id 进来时直接展开对应视图，省去再点一次
  if (initialActionId) {
    void openAction(initialActionId)
  } else if (initialSessionId) {
    void openSession(initialSessionId)
  }
})

// keep-alive 下页面已存在时再次跳进来不会重新挂载：跟上查询参数
watch(
  () => route.query.trace_id,
  (value) => {
    if (typeof value !== 'string' || !value) {
      return
    }
    query.trace_id = value
    search()
  },
)

watch(
  () => route.query.action_id,
  (value) => {
    if (typeof value !== 'string' || !value) {
      return
    }
    query.action_id = value
    search()
    void openAction(value)
  },
)

watch(
  () => route.query.session_id,
  (value) => {
    if (typeof value !== 'string' || !value) {
      return
    }
    query.session_id = value
    search()
    void openSession(value)
  },
)

const { print } = usePrint()

/**
 * 打印当前页的操作日志。
 *
 * 只打印机表格卡片（`.art-table-main`）：工具栏与分页要摘掉，
 * 否则纸面上会出现一排按钮和一个点了也没用的分页器。
 */
function onPrint(): void {
  print('.art-table-main', {
    title: t('cccms.log.printTitle'),
    remove: ['.art-table-toolbar', '.art-table-pager'],
  })
}

async function onExport(): Promise<void> {
  const result = await logExport({ ...query })
  // 一律异步：提示排队后打开全局「导出任务」面板看进度
  ElMessage.success(t('cccms.log.exportQueued', { total: result.total }))
  exportTaskStore.open()
}

/* ---- 详情 ---- */
const detailVisible = ref(false)
const detailLoading = ref(false)
const current = ref<LogRow | null>(null)

/**
 * 打开详情：列表行已裁掉 params / result / ua（控制列表响应体），
 * 先用行数据把抽屉撑起来，再按 id 补拉全文；数据范围由后端兜底。
 */
async function openDetail(row: LogRow): Promise<void> {
  current.value = row
  detailVisible.value = true
  detailLoading.value = true
  try {
    const full = await logDetail(row.id)
    // 连点不同行时，迟到的响应不能覆盖当前行
    if (current.value?.id === row.id) {
      current.value = full
    }
  } catch {
    ElMessage.error(t('cccms.log.detailFailed'))
  } finally {
    detailLoading.value = false
  }
}

/* ---- 删除 ---- */
async function onBatchDelete(): Promise<void> {
  if (selection.value.length === 0) {
    return
  }
  const confirmed = await confirmDanger(
    t('cccms.log.deleteSelectedConfirm', { count: selection.value.length }),
    t('cccms.log.batchDeleteTitle'),
  )
  if (!confirmed) {
    return
  }
  try {
    await logDelete(selection.value.map((row) => row.id))
    ElMessage.success(t('cccms.log.deleteSuccess'))
    load()
  } catch {
    // 失败提示由 request 拦截器统一处理
  }
}

async function onDeleteOne(id: number): Promise<void> {
  const confirmed = await confirmDanger(t('cccms.log.deleteOneConfirm'), t('core.common.delete'))
  if (!confirmed) {
    return
  }
  try {
    await logDelete([id])
    ElMessage.success(t('cccms.log.deleteSuccess'))
    load()
  } catch {
    // 失败提示由 request 拦截器统一处理
  }
}
</script>

<style scoped>
/* ---- 标签页 ---- */
.log-tabs {
  flex: none;
}

.log-title {
  color: var(--art-main);
}

/* 合并列里的次要行（IP / 耗时 / 会话ID） */
.log-sub {
  margin-top: 2px;
  font-size: var(--el-font-size-extra-small);
  color: var(--art-muted);
}

/*
 * 表格字号只有两档，且都跟着表格密度走（14 / 12 / 16 三档 base），不写死 px：
 *   主 = 单元格基准字号（inherit）—— 方法、状态码、操作名称、时间
 *   次 = `--el-font-size-extra-small`  —— 路径、成功/失败、节点、说明、IP、追踪 ID
 *
 * 重要性靠颜色（`--art-main` / `--art-sub` / `--art-muted` / 语义色）与字重区分，
 * 不用 11px / 13px 这种和基准打不上的绝对字号 —— 那正是「有的大有的小」的来源。
 *
 * 请求列与结果列都是「主行 + 次行」两行结构，与「操作人」「追踪」列等高（2×23px）。
 */
.log-request,
.log-result {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  min-width: 0;
}

/* 方法：与操作名称同字号的等宽彩色文字；路径已另起一行，无需再定宽对齐 */
.log-method {
  font-family: Consolas, Monaco, monospace;
  font-size: inherit;
  font-weight: 600;
  letter-spacing: 0.02em;
  cursor: pointer;
  user-select: none;
}

.log-method.is-read {
  color: var(--el-color-primary);
}

.log-method.is-create {
  color: var(--el-color-success);
}

.log-method.is-update {
  color: var(--el-color-warning);
}

.log-method.is-delete {
  color: var(--el-color-danger);
}

.log-method.is-other {
  color: var(--art-muted);
}

/* 选中态只加下划线：颜色已被语义占用，再铺底色会和四种方法色打架 */
.log-method.is-active {
  text-decoration: underline;
  text-underline-offset: 2px;
}

/* 列方向布局里没有 flex: 1 可用，用 width: 100% 撑满单元格宽度才能触发省略号 */
.log-path {
  width: 100%;
  overflow: hidden;
  font-size: var(--el-font-size-extra-small);
  color: var(--art-sub);
  text-overflow: ellipsis;
  white-space: nowrap;
}

/*
 * 结果文字：不参与红绿语义（颜色交给上面那行的状态码），只作第二行的说明，
 * 因此用默认的次要色 + 次档字号，和请求列的路径同一层级。
 */
.log-status {
  font-size: var(--el-font-size-extra-small);
  color: var(--art-sub);
  white-space: nowrap;
  cursor: pointer;
  user-select: none;
}

.log-status.is-active {
  color: var(--el-color-primary);
  text-decoration: underline;
  text-underline-offset: 2px;
}

/* 状态码：等宽 + 加粗，颜色按 2xx / 4xx / 5xx 分级，是这一行的主标识 */
.log-code {
  flex-shrink: 0;
  font-family: Consolas, Monaco, monospace;
  font-size: inherit;
  font-weight: 600;
}

.log-code.is-ok {
  color: var(--art-success);
}

.log-code.is-warn {
  color: var(--el-color-warning);
}

.log-code.is-danger {
  color: var(--art-danger);
}

/* 节点等次要信息统一用次档字号，重要性用更淡的颜色区分而非字号 */
.log-node {
  margin-top: 1px;
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  color: var(--art-muted);
}

.log-msg {
  margin-top: 1px;
  font-size: var(--el-font-size-extra-small);
}

/* 说明跟随记录结果：成功绿、失败红（「登录成功」不应标红） */
.log-msg.is-ok {
  color: var(--art-success);
}

.log-msg.is-danger {
  color: var(--art-danger);
}

.log-trace {
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  user-select: all;
}

/* 追踪列：行首字段标注（操作ID / 会话ID）+ 可换行的 ID */
.log-trace-line {
  display: flex;
  gap: 4px;
  align-items: baseline;
  min-width: 0;
}

.log-trace-tag {
  flex-shrink: 0;
  font-size: var(--el-font-size-extra-small);
  line-height: 1.4;
  color: var(--art-muted);
}

.log-trace-id {
  min-width: 0;
  font-family: Consolas, Monaco, monospace;
  font-size: var(--el-font-size-extra-small);
  line-height: 1.4;
  text-align: left;
  word-break: break-all;
}

.log-trace-btn {
  margin-left: 8px;
}

</style>
