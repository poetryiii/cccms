<template>
  <div class="art-fill">
    <ArtTable
      :columns="columns"
      :data="list"
      :loading="loading"
      :total="total"
      :recycle="recycle"
      selection
      row-key="id"
      v-model:page="page"
      v-model:limit="limit"
      @refresh="load"
      @page-change="onPageChange"
      @size-change="onLimitChange"
      @restore="onRestore"
      @force-delete="onForceDelete"
      @selection-change="onSelectionChange"
    >
      <template #toolbar>
        <el-button v-auth="'cccms:post:save'" type="primary" @click="openCreate"
          ><template #icon><i class="ri-add-line" /></template>
          {{ t('core.common.create') }}
        </el-button>

        <!-- 批量操作：下挂用户的岗位会被后端跳过并回报 -->
        <el-dropdown :disabled="selected.length === 0" @command="onBatchCommand">
          <el-button :disabled="selected.length === 0">
            {{
              selected.length
                ? t('cccms.post.batchActionWithCount', { count: selected.length })
                : t('cccms.post.batchAction')
            }}
            <el-icon class="el-icon--right"><i class="ri-arrow-down-s-line" /></el-icon>
          </el-button>
          <template #dropdown>
            <el-dropdown-menu>
              <el-dropdown-item v-if="hasAuth('cccms:post:batch_status')" command="enable">
                {{ t('cccms.post.batchEnable') }}
              </el-dropdown-item>
              <el-dropdown-item v-if="hasAuth('cccms:post:batch_status')" command="disable">
                {{ t('cccms.post.batchDisable') }}
              </el-dropdown-item>
              <el-dropdown-item v-if="hasAuth('cccms:post:batch_delete')" command="delete" divided>
                {{ t('cccms.post.batchDelete') }}
              </el-dropdown-item>
            </el-dropdown-menu>
          </template>
        </el-dropdown>
      </template>

      <template #toolbar-right>
        <RecycleToggle :active="recycle" :label="t('cccms.post.recycleLabel')" @toggle="toggle" />
      </template>

      <template #status="{ row }">
        <ArtStatusTag :value="row.status" :map="statusMap" />
      </template>

      <template #action="{ row }">
        <el-button v-auth="'cccms:post:update'" link type="primary" @click="openEdit(row)">
          {{ t('core.common.edit') }}
        </el-button>
        <el-popconfirm :title="t('cccms.post.deleteConfirm')" @confirm="onDelete(row.id)">
          <template #reference>
            <el-button v-auth="'cccms:post:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
          </template>
        </el-popconfirm>
      </template>
    </ArtTable>

    <ArtFormDialog
      v-model="formVisible"
      :title="isEdit ? t('cccms.post.editTitle') : t('cccms.post.createTitle')"
      :saving="saving"
      @submit="submitForm"
    >
      <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.BASE">
        <el-form-item :label="t('cccms.post.codeLabel')" prop="code">
          <el-input v-model="form.code" :placeholder="t('cccms.post.codePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.post.nameLabel')" prop="name">
          <el-input v-model="form.name" :placeholder="t('cccms.post.namePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.post.sortLabel')" prop="sort">
          <el-input-number v-model="form.sort" :min="0" />
        </el-form-item>
        <el-form-item :label="t('cccms.post.statusLabel')" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio :value="1">{{ t('cccms.post.enabled') }}</el-radio>
            <el-radio :value="0">{{ t('cccms.post.disabled') }}</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-form>
    </ArtFormDialog>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:post' })

import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import { confirmDanger } from '@/utils/confirm'
import ArtFormDialog from '@/components/core/ArtFormDialog.vue'
import ArtStatusTag, { type StatusMeta } from '@/components/core/ArtStatusTag.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import { useFormDialog } from '@/composables/useFormDialog'
import { useRecycle } from '@/composables/useRecycle'
import { useTable } from '@/composables/useTable'
import { useUserStore } from '@/stores/user'
import {
  postBatchDelete,
  postBatchStatus,
  postDelete,
  postList,
  postSave,
  postUpdate,
  type PostBatchResult,
} from '@/api/post'
import type { ArtTableColumn } from '@/types/table'
import { FORM_LABEL_WIDTH } from '@/utils/form'

const { t } = useI18n({ useScope: 'global' })
/**
 * 批量操作菜单项用 `v-if="hasAuth(...)"` 而不是 `v-auth`：
 * ElDropdownItem 的根节点不是单个元素（内部是 ElRovingFocusItem），
 * 运行时指令挂不上去，Vue 会告警且权限隐藏失效。
 */
const { hasAuth } = useUserStore()

interface Row {
  id: number
  code?: string
  name?: string
  sort?: number
  status?: number
  [key: string]: unknown
}

interface Query {
  name: string
  /** 列头枚举多选，值形如 `1,0` */
  status: string
}

/** 状态标签映射：未命中枚举时回落成中性标签并显示原值 */
const statusMap = computed<Record<string, StatusMeta>>(() => ({
  '1': ['success', t('cccms.post.enabled')],
  '0': ['info', t('cccms.post.disabled')],
}))

// 表格列文案跟随语言切换，用 computed 包裹
const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'id', label: 'ID', width: 76 },
  { prop: 'code', label: t('cccms.post.codeLabel'), minWidth: 150 },
  { prop: 'name', label: t('cccms.post.nameLabel'), minWidth: 150, filter: { type: 'text' } },
  { prop: 'sort', label: t('cccms.post.sortLabel'), width: 90, align: 'center', sortable: 'custom' },
  {
    prop: 'status',
    label: t('cccms.post.statusLabel'),
    width: 90,
    align: 'center',
    slot: 'status',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.post.enabled'), value: 1 },
        { label: t('cccms.post.disabled'), value: 0 },
      ],
    },
  },
  // 操作列：编辑 / 删除，中文约 94px
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 100,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
  },
])

// 回收站开关：必须在 useTable 之前（列表闭包在 setup 阶段就会执行一次）
const { recycle, toggle, onRestore, onForceDelete } = useRecycle('post', {
  reload: () => load(),
})

const { list, loading, total, page, limit, load, onPageChange, onLimitChange } = useTable<Row, Query>({
  api: (params) => postList({ ...params, trashed: recycle.value ? 1 : 0 }),
  initialQuery: { name: '', status: '' },
})

/** 用 type 而非 interface：接口没有隐式索引签名，传给 `Record<string, unknown>` 参数会报错 */
type PostForm = {
  id: number
  code: string
  name: string
  sort: number
  status: number
}

const formRef = ref<FormInstance>()

const {
  visible: formVisible,
  saving,
  form,
  isEdit,
  openCreate,
  openEdit,
  submitForm,
} = useFormDialog<PostForm>({
  empty: () => ({ id: 0, code: '', name: '', sort: 0, status: 1 }),
  submit: (data) => (data.id ? postUpdate(data) : postSave(data)),
  formRef,
  successMessage: () => t('cccms.post.saveSuccess'),
  onSuccess: load,
})

// 校验提示同样走 i18n：用 computed 保证切换语言后规则文案立即更新
const rules = computed<FormRules>(() => ({
  code: [{ required: true, message: t('cccms.post.codeRequired'), trigger: 'blur' }],
  name: [{ required: true, message: t('cccms.post.nameRequired'), trigger: 'blur' }],
}))

async function onDelete(id: number): Promise<void> {
  await postDelete(id)
  ElMessage.success(t('cccms.post.deleteSuccess'))
  load()
}

/* ---------- 批量操作 ---------- */

const selected = ref<Row[]>([])

function onSelectionChange(rows: Row[]): void {
  selected.value = rows
}

/** 越权 / 下挂用户的岗位由后端跳过，这里统一回报 */
function reportBatch(result: PostBatchResult, action: 'enable' | 'disable' | 'delete'): void {
  const doneKey = {
    enable: 'cccms.post.batchEnableSuccess',
    disable: 'cccms.post.batchDisableSuccess',
    delete: 'cccms.post.batchDeleteSuccess',
  }[action]
  const partialKey = {
    enable: 'cccms.post.batchEnablePartial',
    disable: 'cccms.post.batchDisablePartial',
    delete: 'cccms.post.batchDeletePartial',
  }[action]
  if (result.skipped.length > 0) {
    ElMessage.warning(t(partialKey, { count: result.affected, skipped: result.skipped.length }))
  } else {
    ElMessage.success(t(doneKey, { count: result.affected }))
  }
}

async function onBatchCommand(command: string): Promise<void> {
  const ids = selected.value.map((row) => row.id)
  if (ids.length === 0) {
    return
  }
  if (command === 'enable' || command === 'disable') {
    const status = command === 'enable' ? 1 : 0
    const result = await postBatchStatus(ids, status)
    reportBatch(result, command)
    load()
    return
  }
  if (command === 'delete') {
    const confirmed = await confirmDanger(
      t('cccms.post.batchDeleteConfirm', { count: ids.length }),
      t('cccms.post.batchDeleteTitle'),
    )
    if (!confirmed) {
      return
    }
    try {
      const result = await postBatchDelete(ids)
      reportBatch(result, 'delete')
      load()
    } catch {
      // 失败提示由 request 拦截器统一处理
    }
  }
}
</script>
