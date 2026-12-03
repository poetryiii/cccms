<template>
  <div class="art-scroll">
    <el-card shadow="never" class="approval-card">
      <template #header>
        <div class="approval-head">
          <div>
            <div class="approval-title">{{ t('cccms.approval.title') }}</div>
            <div class="approval-subtitle">{{ t('cccms.approval.subtitle') }}</div>
          </div>
          <el-space>
            <el-tag v-if="pending > 0" type="warning" effect="light" round>
              {{ t('cccms.approval.pending') }} {{ pending }}
            </el-tag>
            <el-button :loading="loading" @click="load">{{ t('cccms.approval.refresh') }}</el-button>
          </el-space>
        </div>
      </template>

      <div class="approval-filters">
        <el-select v-model="filters.status" clearable :placeholder="t('cccms.approval.statusFilter')" @change="reload">
          <el-option v-for="(label, value) in statusMap" :key="value" :label="label" :value="Number(value)" />
        </el-select>
        <el-input
          v-model="filters.keyword"
          clearable
          :placeholder="t('cccms.approval.keyword')"
          @keyup.enter="reload"
          @clear="reload"
        />
        <el-button type="primary" @click="reload">{{ t('core.common.search') }}</el-button>
      </div>

      <el-table v-loading="loading" :data="rows" row-key="id">
        <el-table-column :label="t('cccms.approval.actionName')" min-width="220">
          <template #default="{ row }">
            <div class="approval-action">{{ row.title }}</div>
            <div class="approval-muted">{{ row.action }}</div>
          </template>
        </el-table-column>
        <el-table-column prop="apply_username" :label="t('cccms.approval.applicant')" width="130" />
        <el-table-column :label="t('cccms.approval.risk')" width="90">
          <template #default="{ row }">
            <el-tag :type="row.risk >= 3 ? 'danger' : 'warning'" effect="light" size="small">
              {{ row.risk >= 3 ? t('cccms.approval.risk3') : t('cccms.approval.risk2') }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column :label="t('cccms.approval.statusFilter')" width="110">
          <template #default="{ row }">
            <el-tag :type="statusType(row.status)" effect="light" size="small">{{ row.status_text }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="create_time" :label="t('cccms.approval.appliedAt')" width="170" />
        <el-table-column :label="t('core.table.action')" width="220" fixed="right">
          <template #default="{ row }">
            <el-space>
              <el-button link type="primary" @click="openDetail(row)">{{ t('cccms.approval.detail') }}</el-button>
              <el-button v-if="row.can_approve" link type="success" @click="openApprove(row)">
                {{ t('cccms.approval.approve') }}
              </el-button>
              <el-button v-if="row.can_approve" link type="danger" @click="openReject(row)">
                {{ t('cccms.approval.reject') }}
              </el-button>
              <el-button v-if="row.can_revoke" link @click="onRevoke(row)">
                {{ t('cccms.approval.revoke') }}
              </el-button>
            </el-space>
          </template>
        </el-table-column>
        <template #empty>{{ t('cccms.approval.empty') }}</template>
      </el-table>

      <div class="approval-pager">
        <el-pagination
          v-model:current-page="page"
          v-model:page-size="limit"
          :total="total"
          :page-sizes="[15, 30, 50]"
          layout="total, sizes, prev, pager, next"
          @current-change="load"
          @size-change="reload"
        />
      </div>
    </el-card>

    <!-- 详情 -->
    <el-dialog v-model="detailVisible" :title="t('cccms.approval.detail')" width="640px">
      <el-descriptions v-if="current" :column="1" border size="small">
        <el-descriptions-item :label="t('cccms.approval.actionName')">{{ current.title }}</el-descriptions-item>
        <el-descriptions-item :label="t('cccms.approval.applicant')">{{ current.apply_username }}</el-descriptions-item>
        <el-descriptions-item :label="t('cccms.approval.reason')">{{ current.reason || '—' }}</el-descriptions-item>
        <el-descriptions-item :label="t('cccms.approval.params')">
          <pre class="approval-json">{{ JSON.stringify(current.params, null, 2) }}</pre>
        </el-descriptions-item>
        <el-descriptions-item :label="t('cccms.approval.execResult')">
          {{ current.exec_message || t('cccms.approval.noResult') }}
        </el-descriptions-item>
        <el-descriptions-item :label="t('cccms.approval.approver')">
          {{ current.approve_username || '—' }}
        </el-descriptions-item>
        <el-descriptions-item :label="t('cccms.approval.comment')">
          {{ current.approve_comment || '—' }}
        </el-descriptions-item>
      </el-descriptions>
    </el-dialog>

    <!-- 通过 / 驳回 -->
    <el-dialog
      v-model="formVisible"
      :title="mode === 'approve' ? t('cccms.approval.approveTitle') : t('cccms.approval.rejectTitle')"
      width="460px"
    >
      <el-alert
        v-if="mode === 'approve'"
        type="warning"
        :closable="false"
        show-icon
        :title="t('cccms.approval.approveTip')"
        class="approval-dialog-tip"
      />
      <el-form label-position="top">
        <el-form-item :label="t('cccms.approval.comment')" :required="mode === 'reject'">
          <el-input v-model="comment" type="textarea" :rows="3" :placeholder="t('cccms.approval.commentPlaceholder')" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="formVisible = false">{{ t('cccms.approval.cancel') }}</el-button>
        <el-button type="primary" :loading="submitting" @click="onSubmit">{{ t('cccms.approval.submit') }}</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  approvalApprove,
  approvalList,
  approvalRead,
  approvalReject,
  approvalRevoke,
  type ApprovalRow,
} from '@/api/approval'

defineOptions({ name: 'approval' })

const { t } = useI18n({ useScope: 'global' })

const loading = ref(false)
const submitting = ref(false)
const rows = ref<ApprovalRow[]>([])
const total = ref(0)
const page = ref(1)
const limit = ref(15)
const pending = ref(0)
const statusMap = ref<Record<string, string>>({})

const filters = ref<{ status: number | ''; keyword: string }>({ status: '', keyword: '' })

const detailVisible = ref(false)
const current = ref<ApprovalRow | null>(null)

const formVisible = ref(false)
const mode = ref<'approve' | 'reject'>('approve')
const comment = ref('')
const target = ref<ApprovalRow | null>(null)

function statusType(status: number): 'success' | 'warning' | 'danger' | 'info' {
  if (status === 4) return 'success'
  if (status === 5) return 'danger'
  if (status === 0) return 'warning'
  return 'info'
}

async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await approvalList({
      page: page.value,
      limit: limit.value,
      ...(filters.value.status === '' ? {} : { status: filters.value.status }),
      ...(filters.value.keyword ? { keyword: filters.value.keyword } : {}),
    })
    rows.value = result.list
    total.value = result.total
    pending.value = result.pending
    statusMap.value = result.status_map
  } finally {
    loading.value = false
  }
}

function reload(): void {
  page.value = 1
  void load()
}

async function openDetail(row: ApprovalRow): Promise<void> {
  current.value = await approvalRead(row.id)
  detailVisible.value = true
}

function openApprove(row: ApprovalRow): void {
  mode.value = 'approve'
  target.value = row
  comment.value = ''
  formVisible.value = true
}

function openReject(row: ApprovalRow): void {
  mode.value = 'reject'
  target.value = row
  comment.value = ''
  formVisible.value = true
}

async function onSubmit(): Promise<void> {
  const row = target.value
  if (!row) return
  if (mode.value === 'reject' && comment.value.trim() === '') {
    ElMessage.warning(t('cccms.approval.commentRequired'))
    return
  }

  submitting.value = true
  try {
    if (mode.value === 'approve') {
      await approvalApprove({ id: row.id, comment: comment.value })
      ElMessage.success(t('cccms.approval.approved'))
    } else {
      await approvalReject({ id: row.id, comment: comment.value.trim() })
      ElMessage.success(t('cccms.approval.rejected'))
    }
    formVisible.value = false
    await load()
  } finally {
    submitting.value = false
  }
}

async function onRevoke(row: ApprovalRow): Promise<void> {
  await ElMessageBox.confirm(t('cccms.approval.revoke'), t('core.common.tip'), { type: 'warning' })
  await approvalRevoke(row.id)
  ElMessage.success(t('cccms.approval.revoked'))
  await load()
}

onMounted(load)
</script>

<style scoped>
.approval-card {
  border-radius: 8px;
}
.approval-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
}
.approval-title {
  font-size: 16px;
  font-weight: 600;
}
.approval-subtitle {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.approval-filters {
  display: flex;
  gap: 12px;
  margin-bottom: 12px;
}
.approval-filters :deep(.el-select) {
  width: 160px;
}
.approval-filters :deep(.el-input) {
  width: 240px;
}
.approval-action {
  font-weight: 500;
}
.approval-muted {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.approval-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
.approval-json {
  margin: 0;
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-all;
}
.approval-dialog-tip {
  margin-bottom: 12px;
}
</style>
