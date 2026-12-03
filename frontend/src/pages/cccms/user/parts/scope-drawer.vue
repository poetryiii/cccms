<!--
  用户「作用域授权」抽屉。

  回答的是分权时最常被混为一谈的两件事：
    · 用户管理 → 分配角色：**他拥有哪些角色**（人事归属，长期）；
    · 这里：**这些角色在哪些部门生效**（授权事实，可带期限）。

  合在一张表里会互相污染：给某人挂「部门主管」角色，他在所有部门都成了主管；
  而现实里同一个人常常是「A 部门主管、B 部门组员」。所以这里按 (用户, 角色, 部门)
  逐条授权，并支持有效期 —— 临时分权到期后由后端定时任务自动回收，
  页面只需要把「生效中 / 未生效 / 已到期 / 已收回」如实标出来。
-->
<template>
  <el-drawer
    :model-value="open"
    :title="t('cccms.user.scopeTitle', { name: username })"
    :size="panelSize"
    :direction="drawerDirection"
    destroy-on-close
    @update:model-value="(value: boolean) => emit('update:open', value)"
  >
    <div v-loading="loading" class="scope-wrap">
      <div class="scope-tip">{{ t('cccms.user.scopeTip') }}</div>

      <div class="scope-toolbar">
        <el-checkbox v-model="includeInactive" @change="load">
          {{ t('cccms.user.scopeIncludeInactive') }}
        </el-checkbox>
        <el-button
          v-auth="'cccms:role:scope_grant'"
          type="primary"
          size="small"
          :disabled="!heldRoles.length"
          @click="toggleForm"
        >
          <template #icon><i class="ri-add-line" /></template>
          {{ t('cccms.user.scopeGrant') }}
        </el-button>
      </div>

      <!-- 没有角色时不给开表单：后端也会拒（作用域只在持有角色的前提下生效） -->
      <el-alert
        v-if="heldError"
        class="scope-alert"
        type="warning"
        :closable="false"
        show-icon
        :title="t('cccms.user.scopeRoleUnavailable')"
      />
      <el-alert
        v-else-if="heldLoaded && !heldRoles.length"
        class="scope-alert"
        type="info"
        :closable="false"
        show-icon
        :title="t('cccms.user.scopeNoRole')"
      />

      <!-- 授予 / 改期：同一 (用户, 角色, 部门) 只有一条记录，重复提交等于改期 -->
      <div v-if="formOpen" class="scope-form">
        <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.BASE">
          <el-form-item :label="t('cccms.user.scopeRole')" prop="role_id">
            <el-select
              v-model="form.role_id"
              :placeholder="t('cccms.user.scopeRolePlaceholder')"
              style="width: 100%"
            >
              <el-option v-for="role in heldRoles" :key="role.id" :label="role.name" :value="role.id" />
            </el-select>
          </el-form-item>
          <el-form-item :label="t('cccms.user.scopeDept')" prop="dept_id">
            <el-tree-select
              v-model="form.dept_id"
              :data="deptTreeData"
              :props="{ label: 'name', children: 'children' }"
              node-key="id"
              check-strictly
              filterable
              :render-after-expand="false"
              :placeholder="t('cccms.user.scopeDeptPlaceholder')"
              style="width: 100%"
            />
          </el-form-item>
          <el-form-item :label="t('cccms.user.scopeValidFrom')">
            <el-date-picker
              v-model="form.valid_from"
              type="datetime"
              value-format="YYYY-MM-DD HH:mm:ss"
              :placeholder="t('cccms.user.scopeImmediate')"
              style="width: 100%"
            />
          </el-form-item>
          <el-form-item :label="t('cccms.user.scopeValidTo')">
            <el-date-picker
              v-model="form.valid_to"
              type="datetime"
              value-format="YYYY-MM-DD HH:mm:ss"
              :disabled-date="disabledToDate"
              :placeholder="t('cccms.user.scopeLongTerm')"
              style="width: 100%"
            />
          </el-form-item>
          <el-form-item :label="t('cccms.user.scopeReason')">
            <el-input
              v-model="form.reason"
              maxlength="255"
              show-word-limit
              :placeholder="t('cccms.user.scopeReasonPlaceholder')"
            />
          </el-form-item>
          <el-form-item>
            <div class="scope-form-tip">{{ t('cccms.user.scopePeriodTip') }}</div>
          </el-form-item>
        </el-form>
        <div class="scope-form-actions">
          <el-button size="small" @click="closeForm">{{ t('core.common.cancel') }}</el-button>
          <el-button size="small" type="primary" :loading="submitting" @click="submit">
            {{ t('cccms.user.scopeSubmit') }}
          </el-button>
        </div>
      </div>

      <el-table :data="rows" size="small" class="scope-table" :empty-text="t('cccms.user.scopeEmpty')">
        <el-table-column :label="t('cccms.user.scopeRole')" min-width="110">
          <template #default="{ row }">{{ roleName(row.role_id) }}</template>
        </el-table-column>
        <el-table-column :label="t('cccms.user.scopeDept')" min-width="120">
          <template #default="{ row }">{{ deptName(row.dept_id) }}</template>
        </el-table-column>
        <el-table-column :label="t('cccms.user.scopePeriodCol')" min-width="180">
          <template #default="{ row }">
            <div>{{ periodText(row) }}</div>
            <!-- 授权理由要留痕：将来看到一条陌生授权，先看这里写了什么 -->
            <div v-if="row.reason" class="scope-muted" :title="row.reason">
              {{ t('cccms.user.scopeReasonInline') }}：{{ row.reason }}
            </div>
          </template>
        </el-table-column>
        <el-table-column :label="t('cccms.user.scopeStatus')" width="92" align="center">
          <template #default="{ row }">
            <el-tag size="small" effect="plain" :type="statusOf(row).type">{{ statusOf(row).text }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column :label="t('cccms.user.scopeGrantedBy')" width="104">
          <template #default="{ row }">{{ row.granted_by_name || '—' }}</template>
        </el-table-column>
        <el-table-column :label="t('core.table.action')" width="124" align="center">
          <template #default="{ row }">
            <!-- 改期 = 再授予一次（同一组只有一行）；角色已被收回时不给改，改也无效 -->
            <el-button v-if="canReschedule(row)" v-auth="'cccms:role:scope_grant'" link type="primary" @click="openEdit(row)">
              {{ t('cccms.user.scopeReschedule') }}
            </el-button>
            <!-- 已收回的只剩原因可看；未收回的（含已到期但任务还没扫到的）都可手动收回 -->
            <el-button v-if="!row.revoked_at" v-auth="'cccms:role:scope_revoke'" link type="danger" @click="revoke(row)">
              {{ t('cccms.user.scopeRevoke') }}
            </el-button>
            <span v-else-if="!canReschedule(row)" class="scope-muted" :title="row.revoke_reason">
              {{ t('cccms.user.scopeRevoked') }}
            </span>
          </template>
        </el-table-column>
      </el-table>
    </div>
  </el-drawer>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:user:scope-drawer' })

import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { useBreakpoint } from '@/composables/useBreakpoint'
import {
  roleScopeGrant,
  roleScopeRevoke,
  roleScopes,
  roleTree,
  type RoleScopeRow,
  type RoleTreeNode,
} from '@/api/role'
import { deptTree, type DeptNode } from '@/api/dept'
import { userRead } from '@/api/user'
import { FORM_LABEL_WIDTH } from '@/utils/form'

const props = defineProps<{
  open: boolean
  userId: number
  username: string
}>()

const emit = defineEmits<{ 'update:open': [boolean] }>()

const { t } = useI18n({ useScope: 'global' })

const { drawerSize, drawerDirection } = useBreakpoint()
const panelSize = drawerSize('720px')

const rows = ref<RoleScopeRow[]>([])
const loading = ref(false)
/** 打开下拉「是否连历史一起看」；默认只看生效中 */
const includeInactive = ref(false)

/* ---- 角色 / 部门名：列表里只存 ID，名字要现查（改名后也跟着变） ---- */
const roleNames = ref<Map<number, string>>(new Map())
const deptNames = ref<Map<number, string>>(new Map())
const deptTreeData = ref<DeptNode[]>([])
/** 这个用户**已持有**的角色：作用域只在这些角色里选，否则后端会拒 */
const heldRoleIds = ref<number[]>([])
const heldLoaded = ref(false)
/** 拉用户详情失败（如缺「用户详情」权限）：此时授权列表照常可看，只是不能新增 */
const heldError = ref(false)

const heldRoles = computed(() =>
  heldRoleIds.value.map((id) => ({ id, name: roleNames.value.get(id) ?? `#${id}` })),
)

const roleName = (id: number): string => roleNames.value.get(Number(id)) ?? `#${id}`
const deptName = (id: number): string => deptNames.value.get(Number(id)) ?? `#${id}`

function flattenRoles(nodes: RoleTreeNode[]): Map<number, string> {
  const map = new Map<number, string>()
  const walk = (items: RoleTreeNode[]): void => {
    for (const item of items) {
      map.set(Number(item.id), String(item.name ?? ''))
      if (item.children?.length) {
        walk(item.children)
      }
    }
  }
  walk(nodes)
  return map
}

function normalizeDeptIds(nodes: DeptNode[]): DeptNode[] {
  return nodes.map((node) => ({
    ...node,
    id: Number(node.id),
    parent_id: Number(node.parent_id ?? 0),
    ...(node.children?.length ? { children: normalizeDeptIds(node.children) } : {}),
  }))
}

function flattenDepts(nodes: DeptNode[]): Map<number, string> {
  const map = new Map<number, string>()
  const walk = (items: DeptNode[]): void => {
    for (const item of items) {
      map.set(Number(item.id), String(item.name ?? ''))
      if (item.children?.length) {
        walk(item.children)
      }
    }
  }
  walk(nodes)
  return map
}

/**
 * 一次性把「名字字典 + 该用户持有的角色」取回来。
 *
 * 三件事互不依赖，任何一个失败都不该让整个抽屉空着：
 * 名字取不到顶多显示 `#id`，但授权列表本身必须能看。
 */
async function loadContext(): Promise<void> {
  const [roles, depts, detail] = await Promise.allSettled([roleTree(), deptTree(), userRead(props.userId)])

  if (roles.status === 'fulfilled') {
    roleNames.value = flattenRoles(roles.value)
  }
  if (depts.status === 'fulfilled') {
    // bigint 经 PDO 回来可能是字符串，而 el-tree-select 用 `node-key` 的值做匹配：
    // 不归一化的话已选部门回显不出来（只显示一个裸 ID）
    deptTreeData.value = normalizeDeptIds(depts.value)
    deptNames.value = flattenDepts(depts.value)
  }
  if (detail.status === 'fulfilled') {
    const ids = detail.value.role_ids
    heldRoleIds.value = Array.isArray(ids) ? ids.map(Number) : []
    heldLoaded.value = true
    heldError.value = false
  } else {
    heldError.value = true
  }
}

async function load(): Promise<void> {
  if (!props.userId) {
    rows.value = []
    return
  }

  loading.value = true
  try {
    rows.value = await roleScopes({
      user_id: props.userId,
      include_inactive: includeInactive.value ? 1 : 0,
    })
  } finally {
    loading.value = false
  }
}

/* ---- 授予 / 改期 ---- */
const formRef = ref<FormInstance>()
const formOpen = ref(false)
const submitting = ref(false)

const form = reactive<{
  role_id: number | null
  dept_id: number | null
  valid_from: string
  valid_to: string
  reason: string
}>({
  role_id: null,
  dept_id: null,
  valid_from: '',
  valid_to: '',
  reason: '',
})

const rules = computed<FormRules>(() => ({
  role_id: [{ required: true, message: t('cccms.user.scopeRoleRequired'), trigger: 'change' }],
  dept_id: [{ required: true, message: t('cccms.user.scopeDeptRequired'), trigger: 'change' }],
}))

function resetForm(): void {
  form.role_id = null
  form.dept_id = null
  form.valid_from = ''
  form.valid_to = ''
  form.reason = ''
  formRef.value?.clearValidate()
}

function toggleForm(): void {
  formOpen.value = !formOpen.value
  if (formOpen.value) {
    resetForm()
    // 只有一个可选角色时直接选上：分权场景里很少需要犹豫
    if (heldRoles.value.length === 1) {
      form.role_id = heldRoles.value[0].id
    }
  }
}

function closeForm(): void {
  formOpen.value = false
  resetForm()
}

/**
 * 改期：把现有这条记录回填进表单，提交仍走「授予」。
 *
 * 只有角色还挂在这个用户身上时才给入口 —— 角色已被收回时，作用域授权本身
 * 就不再生效（读范围只看持有角色），改期只会得到一条「看起来有效、其实无效」的记录。
 */
function canReschedule(row: RoleScopeRow): boolean {
  return heldRoleIds.value.includes(Number(row.role_id))
}

function openEdit(row: RoleScopeRow): void {
  formOpen.value = true
  form.role_id = Number(row.role_id)
  form.dept_id = Number(row.dept_id)
  form.valid_from = row.valid_from ?? ''
  form.valid_to = row.valid_to ?? ''
  form.reason = row.reason ?? ''
  formRef.value?.clearValidate()
}

/** 截止时间不能早于今天：授一个已经过期的权限，用户看着有权限却不生效 */
function disabledToDate(date: Date): boolean {
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  return date.getTime() < today.getTime()
}

async function submit(): Promise<void> {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid || form.role_id === null || form.dept_id === null) {
    return
  }

  submitting.value = true
  try {
    await roleScopeGrant({
      user_id: props.userId,
      role_id: form.role_id,
      dept_id: form.dept_id,
      // 空串 = 立即生效 / 长期有效，与后端 normalizeTime 的口径一致
      valid_from: form.valid_from,
      valid_to: form.valid_to,
      reason: form.reason.trim(),
    })
    ElMessage.success(t('cccms.user.scopeGrantSuccess'))
    // 生效时间在未来的记录不在「生效中」列表里：授完看不到新行会让人以为没成功，这里顺手把历史打开
    const future = form.valid_from !== '' && new Date(form.valid_from.replace(/-/g, '/')).getTime() > Date.now()
    closeForm()
    includeInactive.value = future
    await load()
  } finally {
    submitting.value = false
  }
}

/* ---- 收回 ---- */
async function revoke(row: RoleScopeRow): Promise<void> {
  try {
    await ElMessageBox.confirm(
      t('cccms.user.scopeRevokeConfirm', { role: roleName(row.role_id), dept: deptName(row.dept_id) }),
      t('core.common.tip'),
      { type: 'warning', confirmButtonText: t('cccms.user.scopeRevoke') },
    )
  } catch {
    return
  }

  await roleScopeRevoke({ id: row.id })
  ElMessage.success(t('cccms.user.scopeRevokeSuccess'))
  await load()
}

/* ---- 展示 ---- */
type TagType = 'primary' | 'success' | 'warning' | 'danger' | 'info'

/**
 * 状态判定顺序与后端一致：先看是否收回，再看时间窗。
 *
 * 「已到期」与「已收回」分开显示，是因为两者之间有窗口：任务每 10 分钟扫一次，
 * 到期但还没被扫到的行 `revoked_at` 仍为空 —— 这段时间它已经不生效，但不该说成已收回。
 */
function statusOf(row: RoleScopeRow): { type: TagType; text: string } {
  if (row.revoked_at) {
    return { type: 'info', text: t('cccms.user.scopeRevoked') }
  }
  if (row.active) {
    return { type: 'success', text: t('cccms.user.scopeActive') }
  }
  if (row.expired) {
    return { type: 'warning', text: t('cccms.user.scopeExpired') }
  }

  return { type: 'info', text: t('cccms.user.scopePending') }
}

function periodText(row: RoleScopeRow): string {
  const from = row.valid_from || t('cccms.user.scopeFromNow')
  const to = row.valid_to || t('cccms.user.scopeUntilNow')

  return `${from} ~ ${to}`
}

// 打开抽屉时重新取样：换人、关掉再开都应该是最新事实
watch(
  () => props.open,
  async (open) => {
    if (!open) {
      return
    }

    closeForm()
    includeInactive.value = false
    await Promise.all([loadContext(), load()])
  },
)
</script>

<style scoped>
.scope-wrap {
  /* 抽屉内容自己要能撑满，否则 loading 遮罩只盖住一小块 */
  min-height: 200px;
}

.scope-tip {
  margin-bottom: 12px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
}

.scope-toolbar {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.scope-alert {
  margin-bottom: 12px;
}

.scope-form {
  padding: 12px 12px 4px;
  margin-bottom: 14px;
  background: var(--art-main-bg-color);
  border-radius: calc(var(--custom-radius) / 2 + 2px);
}

.scope-form-tip {
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
}

.scope-form-actions {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  padding-bottom: 10px;
}

.scope-table {
  width: 100%;
}

.scope-muted {
  font-size: 12px;
  color: var(--art-text-gray-500);
}
</style>
