<template>
  <div class="art-fill">
    <!--
      标签页：定时任务 / 作业队列（后者需要 cccms:job:index，无权限时不渲染入口）。
      bar-only：只渲染切换条，内容由下面的 ArtTable / JobsPanel 各自跟随 activeTab 显示，
      表格的高度链与滚动仍归页面自己管，不会被 el-tabs 的内容区包一层。
    -->
    <ArtTabs v-if="canJobs" v-model="activeTab" class="crontab-tabs" bar-only>
      <el-tab-pane :label="t('cccms.job.tabTasks')" name="tasks" />
      <el-tab-pane :label="t('cccms.job.tabJobs')" name="jobs" />
    </ArtTabs>

    <ArtTable
      v-show="activeTab === 'tasks'"
      :columns="columns"
      :data="list"
      :loading="loading"
      :total="total"
      :recycle="recycle"
      v-model:page="page"
      v-model:limit="limit"
      @refresh="load"
      @page-change="onPageChange"
      @size-change="onLimitChange"
      @restore="onRestore"
      @force-delete="onForceDelete"
    >
      <template #toolbar>
        <el-button v-auth="'cccms:crontab:save'" type="primary" @click="openCreate"
          ><template #icon><i class="ri-add-line" /></template>
          {{ t('cccms.crontab.create') }}
        </el-button>
        <span class="toolbar-tip">{{ t('cccms.crontab.toolbarTip') }}</span>
      </template>

      <template #toolbar-right>
        <RecycleToggle :active="recycle" :label="t('cccms.crontab.recycleLabel')" @toggle="toggle" />
      </template>

      <!-- 任务名 + 长任务标识：一眼看出这个任务是同步跑还是投递队列 -->
      <template #name="{ row }">
        <span>{{ row.name }}</span>
        <el-tooltip v-if="row.long_running === 1" :content="t('cccms.crontab.longRunningTip')" placement="top">
          <el-tag size="small" effect="plain" type="warning" class="long-running-tag">
            {{ t('cccms.crontab.longRunningTag') }}
          </el-tag>
        </el-tooltip>
      </template>

      <template #group_name="{ row }">
        <el-tooltip v-if="row.group_name" :content="groupTip(row.group_name)" placement="top">
          <span
            class="group-cell"
            :class="{ 'is-active': query.group_name === row.group_name }"
            @click="onGroupClick(row.group_name)"
            >{{ row.group_name }}</span
          >
        </el-tooltip>
        <span v-else class="group-empty">—</span>
      </template>

      <template #expression="{ row }">
        <el-tag effect="plain" size="small">{{ row.expression }}</el-tag>
      </template>

      <!-- 表达式说明：与 CronEditor 同源（describeCron + useCronDescription），认不出来显示「自定义表达式」 -->
      <template #desc="{ row }">
        <span class="desc-cell">{{ describe(row.expression) }}</span>
      </template>

      <template #status="{ row }">
        <span class="status-cell">
          <!--
            状态列改成开关：点一下直接启用/停用，不用再进编辑弹窗改状态。
            before-change 里先落库，成功才翻转，失败保持原状（不做乐观更新）。
            运行中只追加一个标签，开关仍可操作（停用只影响后续调度）。
          -->
          <el-switch
            :model-value="row.status === 1"
            :loading="statusSaving === row.id"
            :disabled="!canUpdateStatus || recycle"
            :before-change="() => onToggleStatus(row)"
          />
          <el-tag v-if="row.running === 1" type="warning" effect="dark" size="small">
            {{ t('cccms.crontab.running') }}
          </el-tag>
        </span>
      </template>

      <template #action="{ row }">
        <el-button v-auth="'cccms:crontab:run'" link type="primary" :loading="running === row.id" @click="onRun(row)">
          {{ t('cccms.crontab.runNow') }}
        </el-button>
        <el-button v-auth="'cccms:crontab:logs'" link type="primary" @click="openLogs(row)">
          {{ t('cccms.crontab.logs') }}
        </el-button>
        <el-button v-auth="'cccms:crontab:update'" link type="primary" @click="openEdit(row)">
          {{ t('core.common.edit') }}
        </el-button>
        <el-popconfirm :title="t('cccms.crontab.deleteConfirm')" @confirm="onDelete(row.id)">
          <template #reference>
            <el-button v-auth="'cccms:crontab:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
          </template>
        </el-popconfirm>
      </template>
    </ArtTable>

    <!-- 作业队列：与「定时任务」同一页面切换，队列不可用时导出仍会回落到下载时补生成 -->
    <JobsPanel v-if="canJobs && activeTab === 'jobs'" />

    <!-- 表单 -->
    <el-dialog
      destroy-on-close
      v-model="formVisible"
      :title="form.id ? t('cccms.crontab.editTitle') : t('cccms.crontab.createTitle')"
      :close-on-click-modal="false"
    >
      <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.WIDE">
        <el-form-item :label="t('cccms.crontab.nameLabel')" prop="name">
          <el-input v-model="form.name" :placeholder="t('cccms.crontab.namePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.targetLabel')" prop="target">
          <el-select v-model="form.target" :placeholder="t('cccms.crontab.targetPlaceholder')" style="width: 100%">
            <el-option v-for="item in targets" :key="item.class" :label="item.label" :value="item.class" />
          </el-select>
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.expressionLabel')" prop="expression">
          <CronEditor v-model="form.expression" />
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.paramsLabel')" prop="params">
          <el-input
            v-model="form.params"
            type="textarea"
            :autosize="{ minRows: 2, maxRows: 5 }"
            :placeholder="t('cccms.crontab.paramsPlaceholder')"
          />
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.groupFormLabel')" prop="group_name">
          <el-input v-model="form.group_name" :placeholder="t('cccms.crontab.groupFormPlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.statusLabel')" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio :value="1">{{ t('cccms.crontab.enabled') }}</el-radio>
            <el-radio :value="0">{{ t('cccms.crontab.disabled') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.overlapLabel')" prop="overlap">
          <el-radio-group v-model="form.overlap">
            <el-radio value="skip">{{ t('cccms.crontab.overlapSkip') }}</el-radio>
            <el-radio value="allow">{{ t('cccms.crontab.overlapAllow') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.longRunningLabel')" prop="long_running">
          <el-switch v-model="form.long_running" :active-value="1" :inactive-value="0" />
          <span class="form-tip">{{ t('cccms.crontab.longRunningTip') }}</span>
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.timeoutLabel')" prop="timeout">
          <el-input-number v-model="form.timeout" :min="0" :max="86400" />
          <span class="form-tip">{{ t('cccms.crontab.timeoutTip') }}</span>
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.retryLabel')" prop="retry_times">
          <el-input-number v-model="form.retry_times" :min="0" :max="10" />
          <span class="form-tip">{{ t('cccms.crontab.retryTimesSuffix') }}</span>
          <el-input-number v-model="form.retry_interval" :min="1" :max="86400" />
          <span class="form-tip">{{ t('cccms.crontab.retrySecondsSuffix') }}</span>
        </el-form-item>
        <el-form-item :label="t('cccms.crontab.remarkLabel')" prop="remark">
          <el-input v-model="form.remark" :placeholder="t('cccms.crontab.remarkPlaceholder')" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="formVisible = false">{{ t('core.common.cancel') }}</el-button>
        <el-button type="primary" :loading="saving" @click="submitForm">{{ t('core.common.confirm') }}</el-button>
      </template>
    </el-dialog>

    <!-- 执行日志 + 运行详情：宽屏左右分栏，窄屏自动上下排列 -->
    <el-drawer
      v-model="logVisible"
      :title="t('cccms.crontab.logsTitle', { name: currentTask?.name ?? '' })"
      :size="logDrawerSize"
      class="crontab-log-drawer"
    >
      <!-- 按列表页表格的方式组织：工具条 + 撑满的表格 + 底部固定分页（而不是塞进 drawer footer） -->
      <div class="log-panel">
        <div class="log-toolbar">
          <div class="log-toolbar-left">
            <el-select
              v-model="logStatus"
              clearable
              :placeholder="t('cccms.crontab.allPlaceholder')"
              style="width: 140px"
              @change="onLogFilterChange"
            >
              <el-option :label="t('cccms.crontab.logSuccess')" :value="1" />
              <el-option :label="t('cccms.crontab.logFailed')" :value="0" />
              <el-option :label="t('cccms.crontab.logSkipped')" :value="2" />
              <el-option :label="t('cccms.crontab.logTimeout')" :value="3" />
            </el-select>
            <span class="log-tip">{{ t('cccms.crontab.logDetailTip') }}</span>
          </div>

          <!--
            执行：不用退回列表页找那一行再点「执行」，跑完直接重拉本抽屉的日志 ——
            手工触发的日志由后端同步写入（source=manual），刷新就能看到本次结果。
          -->
          <div class="log-toolbar-right">
            <el-button v-auth="'cccms:crontab:run'" type="primary" :loading="logRunning" @click="onRunFromLogs">
              <template #icon><i class="ri-play-circle-line" /></template>
              {{ t('cccms.crontab.runNow') }}
            </el-button>

            <!--
              手动刷新：长任务的日志由队列进程异步写入，抽屉打开后新日志不会自己冒出来；
              带文字的按钮比纯图标更不容易被当成装饰，loading 直接复用请求态。
            -->
            <el-button :loading="logLoading" @click="loadLogs">
              <template #icon><i class="ri-refresh-line" /></template>
              {{ t('core.common.refresh') }}
            </el-button>
          </div>
        </div>

        <div class="log-layout" :class="{ 'is-stacked': isStacked }">
          <div class="log-table-wrap">
            <el-table
              ref="logTableRef"
              v-loading="logLoading"
              :data="logs"
              row-key="id"
              stripe
              border
              height="100%"
              highlight-current-row
              class="log-table"
              @row-click="onLogRowClick"
            >
              <el-table-column prop="run_time" :label="t('cccms.crontab.logTime')" width="170" />
              <el-table-column :label="t('cccms.crontab.logResult')" width="100" align="center">
                <template #default="{ row }">
                  <el-tag :type="logStatusMeta(row.status).type" effect="light" size="small">
                    {{ t(logStatusMeta(row.status).labelKey) }}
                  </el-tag>
                </template>
              </el-table-column>
              <el-table-column :label="t('cccms.crontab.logSource')" width="90" align="center">
                <template #default="{ row }">
                  {{ sourceLabel(row.source) }}
                </template>
              </el-table-column>
              <el-table-column prop="cost" :label="t('cccms.crontab.logCost')" width="100" align="right" />
              <el-table-column
                prop="output"
                :label="t('cccms.crontab.logOutput')"
                min-width="200"
                show-overflow-tooltip
              />
            </el-table>
          </div>

          <div v-if="!isStacked || selectedLog" class="log-detail">
            <template v-if="selectedLog">
              <div class="log-detail-head">
                <span class="log-detail-title">{{ t('cccms.crontab.logDetailTitle') }}</span>
                <el-button link type="primary" @click="closeLogDetail">
                  {{ t('cccms.crontab.logDetailClose') }}
                </el-button>
              </div>

              <ArtDescriptions :items="logItems" :column="1" size="small" border>
                <template #value-status="{ value }">
                  <el-tag :type="logStatusMeta(Number(value)).type" effect="light" size="small">
                    {{ t(logStatusMeta(Number(value)).labelKey) }}
                  </el-tag>
                </template>
                <template #value-expression="{ value }">
                  <code class="log-code">{{ value || '—' }}</code>
                  <span v-if="value" class="log-desc-text">{{ describe(String(value)) }}</span>
                </template>
                <template #value-target="{ value }">
                  <span class="log-break">{{ value || '—' }}</span>
                </template>
              </ArtDescriptions>

              <div class="log-detail-section">
                <div class="log-detail-label">{{ t('cccms.crontab.paramsLabel') }}</div>
                <pre class="log-pre">{{ logParamsText }}</pre>
              </div>

              <div class="log-detail-section">
                <div class="log-detail-label">{{ t('cccms.crontab.logOutput') }}</div>
                <pre class="log-pre log-pre--output">{{ selectedLog.output || t('cccms.crontab.logOutputEmpty') }}</pre>
              </div>
            </template>

            <el-empty v-else :description="t('cccms.crontab.logDetailEmpty')" :image-size="70" />
          </div>
        </div>

        <div class="log-pager">
          <el-pagination
            :current-page="logPage"
            :page-size="logLimit"
            :total="logTotal"
            :page-sizes="LOG_PAGE_SIZES"
            :layout="logPagerLayout"
            background
            @current-change="onLogPageChange"
            @size-change="onLogLimitChange"
          />
        </div>
      </div>
    </el-drawer>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:crontab' })

import { computed, onMounted, reactive, ref } from 'vue'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import ArtDescriptions, { type DescriptionItem } from '@/components/core/ArtDescriptions.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import ArtTabs from '@/components/core/ArtTabs.vue'
import CronEditor from '@/components/core/CronEditor.vue'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import JobsPanel from './JobsPanel.vue'
import { useCronDescription } from '@/composables/useCronDescription'
import { useRecycle } from '@/composables/useRecycle'
import { useTable } from '@/composables/useTable'
import { useUserStore } from '@/stores/user'
import {
  crontabDelete,
  crontabList,
  crontabLogs,
  crontabRun,
  crontabSave,
  crontabTargets,
  crontabUpdate,
  type CrontabLogRow,
  type CrontabRow,
  type TaskTarget,
} from '@/api/crontab'
import type { ArtTableColumn } from '@/types/table'
import { FORM_LABEL_WIDTH } from '@/utils/form'

interface Query {
  name: string
  group_name: string
  /** 多选值以逗号串传递 */
  status: string
  /** 最近执行时间范围（列头日期筛选写入） */
  start: string
  end: string
  /** 下次执行时间范围（列头日期筛选写入） */
  next_start: string
  next_end: string
}

const { t } = useI18n({ useScope: 'global' })

const userStore = useUserStore()
/** 没有作业查看权限时不渲染 tab 入口，避免「点进去 403」 */
const canJobs = computed(() => userStore.hasAuth('cccms:job:index'))
/** 状态开关会直接落库，需要 update 权限；没权限时开关置灰只读 */
const canUpdateStatus = computed(() => userStore.hasAuth('cccms:crontab:update'))
/** 正在切换状态的任务 id（0 = 空闲） */
const statusSaving = ref(0)
const activeTab = ref<'tasks' | 'jobs'>('tasks')

// 表格列文案跟随语言切换，用 computed 包裹
const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'id', label: 'ID', width: 70 },
  { prop: 'name', label: t('cccms.crontab.nameLabel'), minWidth: 170, filter: { type: 'text' }, slot: 'name' },
  // 分组列的自定义插槽：分组名可点击，点一下筛选该分组，再点取消筛选
  {
    prop: 'group_name',
    label: t('cccms.crontab.groupLabel'),
    width: 130,
    slot: 'group_name',
    filter: { type: 'text' },
  },
  {
    prop: 'expression',
    label: t('cccms.crontab.expressionColumnLabel'),
    width: 160,
    align: 'center',
    slot: 'expression',
  },
  // 表达式说明（与 CronEditor 共用 describeCron，避免两处口径漂移）
  { prop: 'desc', label: t('cccms.crontab.descColumnLabel'), minWidth: 180, slot: 'desc' },
  { prop: 'target', label: t('cccms.crontab.targetColumnLabel'), minWidth: 210 },
  {
    prop: 'status',
    label: t('cccms.crontab.statusLabel'),
    width: 150,
    align: 'center',
    slot: 'status',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.crontab.enabled'), value: 1 },
        { label: t('cccms.crontab.disabled'), value: 0 },
      ],
    },
  },
  {
    prop: 'last_run_time',
    label: t('cccms.crontab.lastRunLabel'),
    width: 170,
    filter: { type: 'date' },
    sortable: 'custom',
  },
  {
    prop: 'next_run_time',
    label: t('cccms.crontab.nextRunLabel'),
    width: 170,
    // next_run_time 由后端用当前时间重算，按库里的值排序会和展示值对不上
    filter: { type: 'date', startKey: 'next_start', endKey: 'next_end' },
  },
  // 操作列：立即执行 / 日志 / 编辑 / 删除，4 个 link 按钮。
  // 宽度不用再手工估：ArtTable 会在渲染后按真实内容（表头 + 按钮）自动定宽，
  // 中英文切换、权限增减按钮都能跟着变；下面的 width 只是量宽完成前的首帧兜底。
  // show-overflow-tooltip 仍然关掉：自动量宽有 1~2px 的取整误差，宁可让按钮换行，
  // 也不要有按钮被 nowrap + overflow:hidden 裁掉。
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 240,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
    showOverflowTooltip: false,
  },
])

// 回收站开关：必须在 useTable 之前（列表闭包在 setup 阶段就会执行一次）
const { recycle, toggle, onRestore, onForceDelete } = useRecycle('crontab', {
  reload: () => load(),
})

const { list, loading, total, page, limit, query, search, load, onPageChange, onLimitChange } = useTable<
  CrontabRow,
  Query
>({
  api: (params) => crontabList({ ...params, trashed: recycle.value ? 1 : 0 }),
  initialQuery: { name: '', group_name: '', status: '', start: '', end: '', next_start: '', next_end: '' },
})

/** 分组名点击：未筛选该分组则筛选，已筛选则取消（与顶部「分组」搜索框共用同一个查询条件，天然联动） */
function onGroupClick(group: string): void {
  if (!group) {
    return
  }
  query.group_name = query.group_name === group ? '' : group
  search()
}

/** 分组名悬浮提示：按当前是否已筛选该分组给出不同文案 */
function groupTip(group: string): string {
  return query.group_name === group ? t('cccms.crontab.groupFilterClearTip') : t('cccms.crontab.groupFilterTip')
}

/* ---- 表达式说明 ---- */

// 与 CronEditor 完全同源：判定 + 文案映射都在 composable 里，这里只调用
const { describe } = useCronDescription()

const targets = ref<TaskTarget[]>([])
const running = ref(0)
const saving = ref(false)

/* ---- 表单 ---- */
const formRef = ref<FormInstance>()
const formVisible = ref(false)
const emptyForm = {
  id: 0,
  name: '',
  group_name: '',
  target: '',
  // 6 段：每天 2 点整（编辑器始终生成 6 段，秒=0 即整分钟触发）
  expression: '0 0 2 * * *',
  params: '',
  status: 1,
  overlap: 'skip',
  // 0 = tick 内同步执行（默认）；1 = 投递作业队列异步执行（长任务）
  long_running: 0,
  timeout: 0,
  retry_times: 0,
  retry_interval: 60,
  remark: '',
}
const form = reactive({ ...emptyForm })

// 校验提示同样走 i18n：用 computed 保证切换语言后规则文案立即更新
const rules = computed<FormRules>(() => ({
  name: [{ required: true, message: t('cccms.crontab.nameRequired'), trigger: 'blur' }],
  target: [{ required: true, message: t('cccms.crontab.targetRequired'), trigger: 'change' }],
  expression: [{ required: true, message: t('cccms.crontab.expressionRequired'), trigger: 'change' }],
}))

function openCreate(): void {
  Object.assign(form, emptyForm)
  formVisible.value = true
}

function openEdit(record: CrontabRow): void {
  Object.assign(form, emptyForm, record)
  const params = record.params
  form.params = params && typeof params === 'object' ? JSON.stringify(params) : String(params ?? '')
  formVisible.value = true
}

async function submitForm(): Promise<void> {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) {
    return
  }

  let params: unknown = {}
  if (form.params && String(form.params).trim() !== '') {
    try {
      params = JSON.parse(form.params)
    } catch {
      ElMessage.error(t('cccms.crontab.invalidParams'))
      return
    }
  }

  saving.value = true
  try {
    const payload = { ...form, params }
    if (form.id) {
      await crontabUpdate(payload)
    } else {
      await crontabSave(payload)
    }
    ElMessage.success(t('cccms.crontab.saveSuccess'))
    formVisible.value = false
    load()
  } finally {
    saving.value = false
  }
}

async function onDelete(id: number): Promise<void> {
  await crontabDelete(id)
  ElMessage.success(t('cccms.crontab.deleteSuccess'))
  load()
}

/**
 * 手动执行一次（不看 cron 表达式）：列表页按钮与日志抽屉按钮共用同一套提示。
 *
 * status !== 1 有两种来源，都走同一个提示：任务本身失败，或重叠保护把它跳过了
 * （`overlap = skip` 且上一次还在跑），后端的 output 里写清了是哪一种。
 */
async function runTask(id: number): Promise<void> {
  const res = await crontabRun(id)
  if (res.status === 1) {
    ElMessage.success(t('cccms.crontab.runSuccess', { cost: res.cost, output: res.output }))
    return
  }
  ElMessage.error(t('cccms.crontab.runFailed', { output: res.output }))
}

async function onRun(record: CrontabRow): Promise<void> {
  running.value = record.id
  try {
    await runTask(record.id)
    load()
  } finally {
    running.value = 0
  }
}

/**
 * 状态开关：先写库，成功再翻本地值；返回 false 时 el-switch 保持原状。
 * 不做乐观更新：否则接口失败时界面显示「已启用」，而调度器其实还在停用，最难排查。
 */
async function onToggleStatus(record: CrontabRow): Promise<boolean> {
  const next = record.status === 1 ? 0 : 1
  statusSaving.value = record.id
  try {
    await crontabUpdate({ id: record.id, status: next })
    record.status = next
    ElMessage.success(next === 1 ? t('cccms.crontab.enableSuccess') : t('cccms.crontab.disableSuccess'))
    return true
  } catch {
    return false
  } finally {
    statusSaving.value = 0
  }
}

/* ---- 执行日志 ---- */
/** 与列表页表格一致的可选每页条数 */
const LOG_PAGE_SIZES = [10, 15, 30, 50, 100]

const logVisible = ref(false)
const logLoading = ref(false)
/** 抽屉里「执行」按钮的独立 loading：与列表页的 running 互不干扰 */
const logRunning = ref(false)
const logs = ref<CrontabLogRow[]>([])
const logPage = ref(1)
const logLimit = ref(10)
const logTotal = ref(0)
/** 结果筛选：'' = 全部 */
const logStatus = ref<number | ''>('')
/** 当前任务（日志抽屉标题 / 运行详情里的任务配置都从这里取） */
const currentTask = ref<CrontabRow | null>(null)
/** 当前选中的执行日志；null = 未选中，右侧（或下方）显示空态 */
const selectedLog = ref<CrontabLogRow | null>(null)
/** 日志表格实例：关闭详情时清掉当前行高亮 */
const logTableRef = ref<{ setCurrentRow: (row?: unknown) => void }>()

/** 窄屏收起「每页条数 / 跳页」（与 ArtTable 的分页器口径一致） */
const isNarrow = useMediaQuery('(max-width: 768px)')
/** 左右空间不够时改为上下排版：表格在上、运行详情在下 */
const isStacked = useMediaQuery('(max-width: 1200px)')
const logPagerLayout = computed(() =>
  isNarrow.value ? 'prev, pager, next' : 'total, sizes, prev, pager, next, jumper',
)
/** 抽屉宽度：窄屏铺满，宽屏最多 1280px */
const logDrawerSize = computed(() => (isNarrow.value ? '100%' : 'min(1280px, 94vw)'))

/** 任务参数格式化：空对象 / 空串显示占位，其余按 JSON 美化 */
const logParamsText = computed(() => {
  const params = currentTask.value?.params
  if (params === undefined || params === null || params === '') {
    return t('cccms.crontab.logParamsEmpty')
  }
  if (typeof params === 'object' && Object.keys(params as Record<string, unknown>).length === 0) {
    return t('cccms.crontab.logParamsEmpty')
  }
  try {
    return typeof params === 'string' ? params : JSON.stringify(params, null, 2)
  } catch {
    return String(params)
  }
})

function openLogs(record: CrontabRow): void {
  currentTask.value = record
  selectedLog.value = null
  logPage.value = 1
  logStatus.value = ''
  logVisible.value = true
  void loadLogs()
}

/** 点击日志行：在右侧（窄屏为下方）展开运行详情 */
function onLogRowClick(row: CrontabLogRow): void {
  selectedLog.value = row
}

/** 关闭详情：同时清掉表格的当前行高亮 */
function closeLogDetail(): void {
  selectedLog.value = null
  logTableRef.value?.setCurrentRow()
}

async function loadLogs(): Promise<void> {
  logLoading.value = true
  // 翻页 / 筛选后旧的选中行已经不在了，清掉避免详情和列表对不上
  selectedLog.value = null
  logTableRef.value?.setCurrentRow()
  try {
    const res = await crontabLogs({
      crontab_id: currentTask.value?.id ?? 0,
      page: logPage.value,
      limit: logLimit.value,
      ...(logStatus.value === '' ? {} : { status: logStatus.value }),
    })
    logs.value = res.list
    logTotal.value = res.total
  } finally {
    logLoading.value = false
  }
}

/**
 * 日志抽屉里的「执行」：跑一次当前任务，然后重拉日志。
 *
 * 为什么两样都刷：
 *   - 日志：后端同步写一条 source=manual 的记录，不重拉就只能看到旧记录；
 *   - 列表：最近执行时间 / 运行中标签也跟着变，关掉抽屉时不该还是旧状态。
 * 日志重拉会清掉右侧运行详情（旧行已不在第一页），这与翻页/筛选的行为一致。
 */
async function onRunFromLogs(): Promise<void> {
  const task = currentTask.value
  if (task === null) return

  logRunning.value = true
  try {
    await runTask(task.id)
    load()
    await loadLogs()
  } finally {
    logRunning.value = false
  }
}

function onLogPageChange(value: number): void {
  logPage.value = value
  void loadLogs()
}

/** 改每页条数：回到第 1 页重新拉（否则可能落在空白页） */
function onLogLimitChange(value: number): void {
  logLimit.value = value
  logPage.value = 1
  void loadLogs()
}

/** 切换结果筛选：回到第 1 页重新拉 */
function onLogFilterChange(): void {
  logPage.value = 1
  void loadLogs()
}

/** 执行日志状态：1 成功 · 0 失败 · 2 跳过 · 3 超时释放（labelKey 在模板里翻译） */
function logStatusMeta(status: number): { labelKey: string; type: 'success' | 'danger' | 'info' | 'warning' } {
  switch (status) {
    case 1:
      return { labelKey: 'cccms.crontab.logSuccess', type: 'success' }
    case 2:
      return { labelKey: 'cccms.crontab.logSkipped', type: 'info' }
    case 3:
      return { labelKey: 'cccms.crontab.logTimeout', type: 'warning' }
    default:
      return { labelKey: 'cccms.crontab.logFailed', type: 'danger' }
  }
}

const SOURCE_LABEL_KEYS: Record<string, string> = {
  cron: 'cccms.crontab.sourceCron',
  // queue = 长任务由作业队列消费（执行体不在调度进程里，日志由作业侧写）
  queue: 'cccms.crontab.sourceQueue',
  retry: 'cccms.crontab.sourceRetry',
  manual: 'cccms.crontab.sourceManual',
  timeout: 'cccms.crontab.sourceTimeout',
}

function sourceLabel(source?: string): string {
  const key = SOURCE_LABEL_KEYS[String(source ?? 'cron')]
  return key ? t(key) : String(source ?? '—')
}

/** 日志详情：值里的「可选表达式说明」「超时/重试兜底文案」都收敛在 formatter 里 */
const logItems = computed<DescriptionItem[]>(() => {
  const log = selectedLog.value
  const task = currentTask.value
  return [
    { key: 'status', label: t('cccms.crontab.logResult'), value: log?.status },
    { key: 'runTime', label: t('cccms.crontab.logTime'), value: log?.run_time },
    { key: 'source', label: t('cccms.crontab.logSource'), value: sourceLabel(log?.source) },
    {
      key: 'cost',
      label: t('cccms.crontab.logCost'),
      value: log?.cost,
      formatter: (value) => `${value ?? 0} ms`,
    },
    { key: 'logId', label: t('cccms.crontab.logId'), value: log?.id, formatter: (value) => `#${value}` },
    { key: 'task', label: t('cccms.crontab.logTask'), value: task?.name },
    { key: 'expression', label: t('cccms.crontab.expressionLabel'), value: task?.expression },
    { key: 'target', label: t('cccms.crontab.targetLabel'), value: task?.target },
    {
      key: 'timeout',
      label: t('cccms.crontab.timeoutLabel'),
      value: task?.timeout,
      formatter: (value) => (value ? `${value}s` : t('cccms.crontab.logUnlimited')),
    },
    {
      key: 'retry',
      label: t('cccms.crontab.retryLabel'),
      value: task,
      formatter: (value) => {
        const task = value as { retry_times?: number; retry_interval?: number } | undefined
        // 有重试次数才有意义展示间隔：`3 × / 60s`
        return task?.retry_times ? `${task.retry_times} × / ${task.retry_interval}s` : t('cccms.crontab.logNone')
      },
    },
  ]
})

onMounted(async () => {
  targets.value = await crontabTargets()
})
</script>

<style scoped>
/* 切换条不参与高度分配：剩下的高度全给表格 / 作业面板 */
.crontab-tabs {
  flex: none;
  margin-bottom: 10px;
}

.toolbar-tip {
  font-size: 12px;
  color: var(--art-muted);
}

.status-cell {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
}

.form-tip {
  margin-left: 8px;
  font-size: 12px;
  color: var(--art-muted);
}

/* ---- 分组列：分组名可点击筛选 ---- */
.group-cell {
  display: inline-flex;
  align-items: center;
  padding: 1px 6px;
  color: var(--el-color-primary);
  cursor: pointer;
  border-radius: 4px;
  transition:
    background-color 0.2s,
    color 0.2s;
}

.group-cell:hover {
  background-color: var(--el-color-primary-light-9);
}

/* 已按该分组筛选：实心高亮，一眼看出当前生效的筛选 */
.group-cell.is-active {
  color: #fff;
  background-color: var(--el-color-primary);
}

.group-empty {
  color: var(--art-muted);
}

/* 长任务标识：跟在任务名后面，不换行、不抢视觉重点 */
.long-running-tag {
  margin-left: 6px;
  vertical-align: middle;
}

/* ---- 执行日志抽屉：工具条 + 左右分栏（表格 / 运行详情）+ 底部固定分页 ---- */
.log-panel {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
}

.log-toolbar {
  display: flex;
  flex-shrink: 0;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.log-toolbar-left {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}

/* 执行 / 刷新：窄屏时整组掉到下一行，两个按钮之间不要贴在一起 */
.log-toolbar-right {
  display: flex;
  flex-shrink: 0;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.log-tip {
  font-size: 12px;
  color: var(--art-muted);
}

.log-layout {
  display: flex;
  flex: 1;
  gap: 16px;
  min-height: 0;
}

.log-table-wrap {
  flex: 1 1 58%;
  min-width: 0;
  min-height: 0;
}

/* 运行详情：宽屏在右侧独立滚动 */
.log-detail {
  flex: 1 1 42%;
  min-width: 0;
  padding-left: 16px;
  overflow-y: auto;
  border-left: 1px solid var(--art-card-border);
}

/* 窄屏上下排版：表格在上，详情在下（各自滚动，互不挤占） */
.log-layout.is-stacked {
  flex-direction: column;
  gap: 12px;
}

.log-layout.is-stacked .log-table-wrap {
  flex: 1 1 50%;
}

.log-layout.is-stacked .log-detail {
  flex: 0 0 auto;
  max-height: 46%;
  padding: 12px 0 0;
  border-top: 1px solid var(--art-card-border);
  border-left: 0;
}

.log-table :deep(.el-table__body tr) {
  cursor: pointer;
}

.log-detail-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.log-detail-title {
  font-size: 14px;
  font-weight: 600;
  color: var(--art-main);
}

.log-detail-label {
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 600;
  color: var(--art-main);
}

.log-detail-section {
  margin-top: 14px;
}

.log-code {
  padding: 1px 6px;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  color: var(--art-main);
  background: var(--el-fill-color-light);
  border-radius: 4px;
}

.log-desc-text {
  margin-left: 8px;
  font-size: 12px;
  color: var(--art-muted);
}

.log-break {
  word-break: break-all;
}

.log-pre {
  max-height: 220px;
  padding: 10px 12px;
  margin: 0;
  overflow: auto;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-main);
  white-space: pre-wrap;
  word-break: break-word;
  background: var(--el-fill-color-lighter);
  border-radius: 6px;
}

.log-pre--output {
  min-height: 80px;
}

.log-pager {
  display: flex;
  flex-shrink: 0;
  justify-content: flex-end;
  padding-top: 12px;
}
</style>
