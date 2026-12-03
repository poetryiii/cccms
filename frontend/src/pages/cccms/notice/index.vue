<template>
  <div class="art-fill">
    <ArtTable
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
        <el-button v-auth="'cccms:notice:save'" type="primary" @click="openCreate"
          ><template #icon><i class="ri-add-line" /></template>
          {{ t('core.common.create') }}
        </el-button>
      </template>

      <template #toolbar-right>
        <RecycleToggle :active="recycle" :label="t('cccms.notice.recycleLabel')" @toggle="toggle" />
      </template>

      <template #type="{ row }">
        <ArtStatusTag :value="row.type" :map="typeMap" effect="plain" :round="false" />
      </template>

      <template #level="{ row }">
        <ArtStatusTag :value="row.level" :map="levelMap" :round="false" />
      </template>

      <template #status="{ row }">
        <ArtStatusTag :value="row.status" :map="statusMap" />
      </template>

      <template #scope="{ row }">
        <el-tag :type="scopeTagType(row.scope)" effect="plain" size="small">
          {{ scopeLabel(row.scope) }}
        </el-tag>
      </template>

      <template #action="{ row }">
        <el-button v-auth="'cccms:notice:report'" link type="success" @click="openReport(row)">
          {{ t('cccms.notice.report') }}
        </el-button>
        <el-button v-auth="'cccms:notice:update'" link type="primary" @click="openEdit(row)">
          {{ t('core.common.edit') }}
        </el-button>
        <el-popconfirm :title="t('cccms.notice.deleteConfirm')" @confirm="onDelete(row.id)">
          <template #reference>
            <el-button v-auth="'cccms:notice:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
          </template>
        </el-popconfirm>
      </template>
    </ArtTable>

    <ArtFormDialog
      v-model="formVisible"
      :title="isEdit ? t('cccms.notice.editTitle') : t('cccms.notice.createTitle')"
      :saving="saving"
      @submit="submitForm"
    >
      <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.BASE">
        <el-form-item :label="t('cccms.notice.titleLabel')" prop="title">
          <el-input
            v-model="form.title"
            :placeholder="t('cccms.notice.titlePlaceholder')"
            maxlength="128"
            show-word-limit
          />
        </el-form-item>
        <el-form-item :label="t('cccms.notice.typeLabel')" prop="type">
          <el-radio-group v-model="form.type">
            <el-radio :value="1">{{ t('cccms.notice.typeNotification') }}</el-radio>
            <el-radio :value="2">{{ t('cccms.notice.typeAnnouncement') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item :label="t('cccms.notice.levelLabel')" prop="level">
          <el-radio-group v-model="form.level">
            <el-radio :value="1">{{ t('cccms.notice.levelNormal') }}</el-radio>
            <el-radio :value="2">{{ t('cccms.notice.levelImportant') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item :label="t('cccms.notice.statusLabel')" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio :value="1">{{ t('cccms.notice.publish') }}</el-radio>
            <el-radio :value="0">{{ t('cccms.notice.draft') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item :label="t('cccms.notice.scopeLabel')" prop="scope">
          <el-radio-group v-model="form.scope" @change="onScopeChange">
            <el-radio :value="0">{{ t('cccms.notice.scopeAll') }}</el-radio>
            <el-radio :value="1">{{ t('cccms.notice.scopeDept') }}</el-radio>
            <el-radio :value="2">{{ t('cccms.notice.scopeRole') }}</el-radio>
            <el-radio :value="3">{{ t('cccms.notice.scopeUser') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="form.scope === 1" :label="t('cccms.notice.selectDeptLabel')">
          <ArtNodePicker v-model="form.target_ids" :data="options.depts" multiple />
          <i18n-t keypath="cccms.notice.scopeDeptTip" scope="global" tag="div" class="form-tip">
            <template #sub>
              <b>{{ t('cccms.notice.scopeDeptTipSub') }}</b>
            </template>
          </i18n-t>
        </el-form-item>
        <el-form-item v-if="form.scope === 2" :label="t('cccms.notice.selectRoleLabel')">
          <ArtNodePicker v-model="form.target_ids" :data="options.roles" multiple />
          <i18n-t keypath="cccms.notice.scopeRoleTip" scope="global" tag="div" class="form-tip">
            <template #sub>
              <b>{{ t('cccms.notice.scopeRoleTipSub') }}</b>
            </template>
          </i18n-t>
        </el-form-item>
        <el-form-item v-if="form.scope === 3" :label="t('cccms.notice.selectUserLabel')">
          <!-- 换成人员选择弹窗：原来是一个远程多选下拉，选到 20 人以上就只剩一排标签，看不出都选了谁 -->
          <div class="user-picker-row">
            <el-button @click="userPickerOpen = true">
              <template #icon><i class="ri-user-line" /></template>
              {{
                form.target_ids.length
                  ? t('cccms.notice.userPicked', { count: form.target_ids.length })
                  : t('cccms.notice.pickUsers')
              }}
            </el-button>
            <ArtUserPicker
              v-model:open="userPickerOpen"
              v-model="form.target_ids"
              :title="t('cccms.notice.selectUserLabel')"
              :search="searchUsers"
              :resolve-names="resolveUserNames"
              :label-fn="userLabel"
            />
          </div>
          <div class="form-tip">{{ t('cccms.notice.scopeUserTip') }}</div>
        </el-form-item>
        <el-form-item :label="t('cccms.notice.publishAtLabel')">
          <el-date-picker
            v-model="form.publish_at"
            type="datetime"
            value-format="YYYY-MM-DD HH:mm:ss"
            :placeholder="t('cccms.notice.publishAtPlaceholder')"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item :label="t('cccms.notice.expireAtLabel')">
          <el-date-picker
            v-model="form.expire_at"
            type="datetime"
            value-format="YYYY-MM-DD HH:mm:ss"
            :placeholder="t('cccms.notice.expireAtPlaceholder')"
            style="width: 100%"
          />
        </el-form-item>
        <!-- 正文是长文，用富文本编辑器；备注/说明这类短文本仍用 textarea -->
        <el-form-item :label="t('cccms.notice.contentLabel')" prop="content">
          <ArtRichEditor v-model="form.content" :placeholder="t('cccms.notice.contentPlaceholder')" :min-height="220" />
        </el-form-item>
      </el-form>
    </ArtFormDialog>

    <!-- 已读回执统计报表 -->
    <el-dialog
      destroy-on-close
      v-model="reportVisible"
      :title="t('cccms.notice.reportTitle', { title: report.notice.title })"
      :close-on-click-modal="false"
    >
      <div class="report-summary">
        <el-tag type="info" effect="plain">{{ t('cccms.notice.reportShouldRead', { count: report.total }) }}</el-tag>
        <el-tag type="success" effect="plain">{{ t('cccms.notice.reportRead', { count: report.read }) }}</el-tag>
        <el-tag type="warning" effect="plain">{{ t('cccms.notice.reportUnread', { count: report.unread }) }}</el-tag>
        <el-radio-group v-model="reportView" size="small" class="report-switch" @change="onReportViewChange">
          <el-radio-button value="read">{{ t('cccms.notice.reportReadDetail') }}</el-radio-button>
          <el-radio-button value="unread">{{ t('cccms.notice.reportUnreadDetail') }}</el-radio-button>
        </el-radio-group>
      </div>
      <el-table v-loading="reportLoading" :data="report.list" size="small" border>
        <el-table-column prop="user_id" :label="t('cccms.notice.userIdLabel')" width="90" />
        <el-table-column prop="username" :label="t('cccms.notice.usernameLabel')" min-width="120" />
        <el-table-column prop="nickname" :label="t('cccms.notice.nicknameLabel')" min-width="120" />
        <el-table-column prop="read_time" :label="t('cccms.notice.readTimeLabel')" min-width="170">
          <template #default="{ row }">{{ row.read_time || '—' }}</template>
        </el-table-column>
      </el-table>
      <div class="report-pager">
        <el-pagination
          layout="total, prev, pager, next"
          :total="report.total"
          :page-size="reportLimit"
          :current-page="reportPage"
          @current-change="onReportPageChange"
        />
      </div>
      <template #footer>
        <el-button @click="reportVisible = false">{{ t('cccms.notice.close') }}</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:notice' })

import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import ArtFormDialog from '@/components/core/ArtFormDialog.vue'
import ArtRichEditor from '@/components/core/ArtRichEditor.vue'
import ArtStatusTag, { type StatusMeta } from '@/components/core/ArtStatusTag.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import ArtNodePicker from '@/components/core/ArtNodePicker.vue'
import ArtUserPicker from '@/components/core/ArtUserPicker.vue'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import { useFormDialog } from '@/composables/useFormDialog'
import { useRecycle } from '@/composables/useRecycle'
import { useTable } from '@/composables/useTable'
import {
  noticeDelete,
  noticeList,
  noticeOptions,
  noticeReport,
  noticeSave,
  noticeUpdate,
  noticeUsers,
  type NoticeOptions,
  type NoticeReport,
  type NoticeRow,
  type NoticeUserOption,
} from '@/api/notice'
import type { ArtTableColumn } from '@/types/table'
import { FORM_LABEL_WIDTH } from '@/utils/form'

const { t } = useI18n({ useScope: 'global' })

/** 公告类型（2 公告 / 1 通知）：外层用 plain 效果，与原样式一致 */
const typeMap = computed<Record<string, StatusMeta>>(() => ({
  '2': ['primary', t('cccms.notice.typeAnnouncement')],
  '1': ['info', t('cccms.notice.typeNotification')],
}))

/** 级别（2 重要 / 1 普通） */
const levelMap = computed<Record<string, StatusMeta>>(() => ({
  '2': ['danger', t('cccms.notice.levelImportant')],
  '1': ['info', t('cccms.notice.levelNormal')],
}))

/** 发布状态（1 已发布 / 0 草稿） */
const statusMap = computed<Record<string, StatusMeta>>(() => ({
  '1': ['success', t('cccms.notice.published')],
  '0': ['warning', t('cccms.notice.draft')],
}))

interface Query {
  title: string
  /** 多选值以逗号串传递 */
  type: string
  level: string
  status: string
  scope: string
  /** 创建时间范围（列头时间筛选写入） */
  start: string
  end: string
  /** 发布时间范围 */
  publish_start: string
  publish_end: string
  /** 到期时间范围 */
  expire_start: string
  expire_end: string
}

// 表格列文案跟随语言切换，用 computed 包裹
const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'id', label: 'ID', width: 76 },
  { prop: 'title', label: t('cccms.notice.titleLabel'), minWidth: 220, filter: { type: 'text' } },
  {
    prop: 'type',
    label: t('cccms.notice.typeLabel'),
    width: 90,
    align: 'center',
    slot: 'type',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.notice.typeNotification'), value: 1 },
        { label: t('cccms.notice.typeAnnouncement'), value: 2 },
      ],
    },
  },
  {
    prop: 'level',
    label: t('cccms.notice.levelLabel'),
    width: 90,
    align: 'center',
    slot: 'level',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.notice.levelNormal'), value: 1 },
        { label: t('cccms.notice.levelImportant'), value: 2 },
      ],
    },
  },
  {
    prop: 'status',
    label: t('cccms.notice.statusLabel'),
    width: 100,
    align: 'center',
    slot: 'status',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.notice.published'), value: 1 },
        { label: t('cccms.notice.draft'), value: 0 },
      ],
    },
  },
  {
    prop: 'scope',
    label: t('cccms.notice.scopeLabel'),
    width: 110,
    align: 'center',
    slot: 'scope',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.notice.scopeAll'), value: 0 },
        { label: t('cccms.notice.scopeDept'), value: 1 },
        { label: t('cccms.notice.scopeRole'), value: 2 },
        { label: t('cccms.notice.scopeUser'), value: 3 },
      ],
    },
  },
  // 发布时间 / 到期时间各用一组 startKey / endKey，避免和创建时间范围互相覆盖
  {
    prop: 'publish_at',
    label: t('cccms.notice.publishAtLabel'),
    width: 170,
    filter: { type: 'date', startKey: 'publish_start', endKey: 'publish_end' },
    sortable: 'custom',
  },
  {
    prop: 'expire_at',
    label: t('cccms.notice.expireAtLabel'),
    width: 170,
    filter: { type: 'date', startKey: 'expire_start', endKey: 'expire_end' },
    sortable: 'custom',
  },
  { prop: 'read_count', label: t('cccms.notice.readCountLabel'), width: 110, align: 'right', sortable: 'custom' },
  { prop: 'create_time', label: t('cccms.notice.createdAtLabel'), width: 170, filter: { type: 'date' } },
  // 操作列：回执 / 编辑 / 删除，中文约 132px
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

// 投放范围 → 语言包 key（整句在语言包里，这里只做映射）
const SCOPE_KEYS: Record<number, string> = {
  0: 'cccms.notice.scopeAll',
  1: 'cccms.notice.scopeDept',
  2: 'cccms.notice.scopeRole',
  3: 'cccms.notice.scopeUser',
}

function scopeLabel(scope: number): string {
  return t(SCOPE_KEYS[scope] ?? SCOPE_KEYS[0])
}

function scopeTagType(scope: number): 'info' | 'primary' | 'success' | 'warning' | 'danger' {
  return scope === 0 ? 'info' : 'primary'
}

// 回收站开关：必须在 useTable 之前（列表闭包在 setup 阶段就会执行一次）
const { recycle, toggle, onRestore, onForceDelete } = useRecycle('notice', {
  reload: () => load(),
})

const { list, loading, total, page, limit, load, onPageChange, onLimitChange } = useTable<NoticeRow, Query>({
  api: (params) => noticeList({ ...params, trashed: recycle.value ? 1 : 0 }),
  initialQuery: {
    title: '',
    type: '',
    level: '',
    status: '',
    scope: '',
    start: '',
    end: '',
    publish_start: '',
    publish_end: '',
    expire_start: '',
    expire_end: '',
  },
})

/** 用 type 而非 interface：接口没有隐式索引签名，传给 `Record<string, unknown>` 参数会报错 */
type NoticeForm = {
  id: number
  title: string
  type: number
  level: number
  status: number
  scope: number
  target_ids: number[]
  publish_at: string | null
  expire_at: string | null
  content: string
}

const formRef = ref<FormInstance>()

const {
  visible: formVisible,
  saving,
  form,
  isEdit,
  openCreate: openCreateForm,
  openEdit: openEditForm,
  submitForm,
} = useFormDialog<NoticeForm>({
  empty: () => ({
    id: 0,
    title: '',
    type: 1,
    level: 1,
    status: 1,
    scope: 0,
    target_ids: [],
    publish_at: null,
    expire_at: null,
    content: '',
  }),
  // 投放目标校验放在这里：保证「表单校验 → 业务校验 → 提交」的顺序与之前一致
  beforeSubmit: (data) =>
    data.scope === 0 || (Array.isArray(data.target_ids) && data.target_ids.length > 0)
      ? true
      : t('cccms.notice.targetRequired'),
  submit: (data) => {
    const payload = { ...data, target_ids: data.scope === 0 ? [] : data.target_ids }
    return data.id ? noticeUpdate(payload) : noticeSave(payload)
  },
  formRef,
  successMessage: () => t('cccms.notice.saveSuccess'),
  onSuccess: load,
})

// 校验提示同样走 i18n：用 computed 保证切换语言后规则文案立即更新
const rules = computed<FormRules>(() => ({
  title: [{ required: true, message: t('cccms.notice.titleRequired'), trigger: 'blur' }],
}))

// ---- 投放目标候选 ----
const options = reactive<NoticeOptions>({ depts: [], roles: [] })

async function loadOptions(): Promise<void> {
  const data = await noticeOptions()
  options.depts = data.depts ?? []
  options.roles = data.roles ?? []
}

/* ---- 指定用户：人员选择弹窗（ArtUserPicker） ---- */

const userPickerOpen = ref(false)

/** 展示文本：`用户名（昵称）`，昵称为空时只显示用户名 */
function userLabel(row: Record<string, any>): string {
  const name = String(row.username ?? '')
  const nick = String(row.nickname ?? '')
  return nick ? `${name}（${nick}）` : name
}

/** 远程搜索：后端已按关键词模糊匹配，返回的行带 id / username / nickname */
function searchUsers(keyword: string): Promise<NoticeUserOption[]> {
  return noticeUsers({ keyword })
}

/** 弹窗顶部的已选标签按 id 批量回显（后端支持 ids 精确查询） */
async function resolveUserNames(ids: number[]): Promise<{ id: number; name: string }[]> {
  if (!ids.length) {
    return []
  }
  const rows = await noticeUsers({ ids })
  return rows.map((row) => ({ id: row.id, name: userLabel(row) }))
}

/** 切换投放范围时清空已选目标，避免带上上一个范围残留的 id */
function onScopeChange(): void {
  form.target_ids = []
}

function openCreate(): void {
  userPickerOpen.value = false
  openCreateForm({ target_ids: [] })
}

function openEdit(row: NoticeRow): void {
  // 列表行已携带 content / target_ids 等全部字段，直接回填，省一次详情请求
  const scope = row.scope ?? 0
  const targetIds = Array.isArray(row.target_ids) ? [...row.target_ids] : []
  // 已选人员的姓名由弹窗打开时按 id 回显（见 resolveUserNames），这里不用预加载
  userPickerOpen.value = false
  openEditForm({
    id: row.id,
    title: row.title,
    type: row.type,
    level: row.level,
    status: row.status,
    scope,
    target_ids: targetIds,
    publish_at: row.publish_at,
    expire_at: row.expire_at,
    content: row.content,
  })
}

async function onDelete(id: number): Promise<void> {
  await noticeDelete(id)
  ElMessage.success(t('cccms.notice.deleteSuccess'))
  load()
}

// ---- 已读回执报表 ----
const reportVisible = ref(false)
const reportLoading = ref(false)
const report = ref<NoticeReport>({
  notice: { id: 0, title: '', scope: 0 },
  total: 0,
  read: 0,
  unread: 0,
  list: [],
})
const reportView = ref<'read' | 'unread'>('read')
const reportPage = ref(1)
const reportLimit = ref(15)

async function openReport(row: NoticeRow): Promise<void> {
  reportVisible.value = true
  reportView.value = 'read'
  reportPage.value = 1
  report.value = {
    notice: { id: row.id, title: row.title, scope: row.scope ?? 0 },
    total: 0,
    read: 0,
    unread: 0,
    list: [],
  }
  await loadReport(row.id)
}

async function loadReport(id: number): Promise<void> {
  reportLoading.value = true
  try {
    report.value = await noticeReport({ id, view: reportView.value, page: reportPage.value, limit: reportLimit.value })
  } finally {
    reportLoading.value = false
  }
}

function onReportViewChange(): void {
  reportPage.value = 1
  loadReport(report.value.notice.id)
}

function onReportPageChange(p: number): void {
  reportPage.value = p
  loadReport(report.value.notice.id)
}

loadOptions()
</script>

<style scoped>
.user-picker-row {
  display: flex;
  gap: 8px;
  align-items: center;
}

.form-tip {
  width: 100%;
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--art-muted);
}

.report-summary {
  display: flex;
  gap: 8px;
  align-items: center;
  margin-bottom: 12px;
}

.report-switch {
  margin-left: auto;
}

.report-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
