<template>
  <div class="art-fill">
    <ArtSplitView aside-width="240px">
      <template #aside>
        <ArtTreePanel
          :title="t('cccms.dept.treeTitle')"
          :data="treeData"
          :current-key="currentId"
          @node-click="onNodeClick"
        />
      </template>

      <ArtTable
        :columns="columns"
        :data="tableData"
        :loading="loading"
        :pagination="false"
        :recycle="recycle"
        tree
        @refresh="load"
        @restore="onRestore"
        @force-delete="onForceDelete"
      >
        <template #toolbar>
          <el-button v-auth="'cccms:dept:save'" type="primary" @click="openCreate()"
            ><template #icon><i class="ri-add-line" /></template>
            {{ t('core.common.create') }}
          </el-button>
          <el-tag v-if="currentId" type="info" closable @close="currentId = 0">
            {{ t('cccms.dept.filteredLabel', { name: currentNodeName }) }}
          </el-tag>
          <span v-else class="toolbar-tip">{{ t('cccms.dept.treeTip') }}</span>
        </template>

        <template #toolbar-right>
          <RecycleToggle :active="recycle" :label="t('cccms.dept.recycleLabel')" @toggle="toggle" />
        </template>

        <template #status="{ row }">
          <ArtStatusTag :value="row.status" :map="statusMap" />
        </template>

        <template #action="{ row }">
          <el-button v-auth="'cccms:dept:save'" link type="primary" @click="createChild(row)">
            {{ t('cccms.dept.addChild') }}
          </el-button>
          <el-button v-auth="'cccms:dept:update'" link type="primary" @click="openEdit(row)">
            {{ t('core.common.edit') }}
          </el-button>
          <el-button v-auth="'cccms:dept:member'" link type="primary" @click="openMembers(row)">
            {{ t('core.common.member.title') }}
          </el-button>
          <el-popconfirm :title="t('cccms.dept.deleteConfirm')" @confirm="onDelete(row.id)">
            <template #reference>
              <el-button v-auth="'cccms:dept:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
            </template>
          </el-popconfirm>
        </template>
      </ArtTable>
    </ArtSplitView>

    <ArtFormDialog
      v-model="formVisible"
      :title="isEdit ? t('cccms.dept.editTitle') : t('cccms.dept.createTitle')"
      :saving="saving"
      @submit="submitForm"
    >
      <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.BASE">
        <el-form-item :label="t('cccms.dept.parentLabel')" prop="parent_id">
          <el-tree-select
            v-model="form.parent_id"
            :data="parentOptions"
            :props="{ label: 'name', children: 'children' }"
            node-key="id"
            check-strictly
            :placeholder="t('cccms.dept.topLevel')"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item :label="t('cccms.dept.nameLabel')" prop="name">
          <el-input v-model="form.name" :placeholder="t('cccms.dept.namePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.dept.leaderLabel')" prop="leader">
          <el-input v-model="form.leader" :placeholder="t('cccms.dept.leaderPlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.dept.phoneLabel')" prop="phone">
          <el-input v-model="form.phone" :placeholder="t('cccms.dept.phonePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.dept.emailLabel')" prop="email">
          <el-input v-model="form.email" :placeholder="t('cccms.dept.emailPlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.dept.sortLabel')" prop="sort">
          <el-input-number v-model="form.sort" :min="0" />
        </el-form-item>
        <el-form-item :label="t('cccms.dept.statusLabel')" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio :value="1">{{ t('cccms.dept.enabled') }}</el-radio>
            <el-radio :value="0">{{ t('cccms.dept.disabled') }}</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-form>
    </ArtFormDialog>

    <!-- 成员抽屉：增量增删，不影响成员原有的其它部门归属 -->
    <ArtMemberDrawer
      v-model:open="memberOpen"
      :target-id="memberTarget?.id ?? 0"
      :title="memberTitle"
      :list-api="deptUsers"
      :candidates-api="deptUserCandidates"
      :add-api="deptUsersAdd"
      :remove-api="deptUsersRemove"
      add-auth="cccms:dept:member_add"
      remove-auth="cccms:dept:member_remove"
    />
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:dept' })

import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import ArtFormDialog from '@/components/core/ArtFormDialog.vue'
import ArtStatusTag, { type StatusMeta } from '@/components/core/ArtStatusTag.vue'
import ArtSplitView from '@/components/core/ArtSplitView.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import { useFormDialog } from '@/composables/useFormDialog'
import { useRecycle } from '@/composables/useRecycle'
import { useTableFilter } from '@/composables/useTable'
import ArtTreePanel from '@/components/core/ArtTreePanel.vue'
import ArtMemberDrawer from '@/components/core/ArtMemberDrawer.vue'
import {
  deptDelete,
  deptSave,
  deptTree,
  deptUpdate,
  deptUserCandidates,
  deptUsers,
  deptUsersAdd,
  deptUsersRemove,
} from '@/api/dept'
import type { ArtTableColumn } from '@/types/table'
import { filterTree, findTreeNode, matchEnum } from '@/utils/tree'
import { FORM_LABEL_WIDTH } from '@/utils/form'

const { t } = useI18n({ useScope: 'global' })

interface Row {
  id: number
  name?: string
  leader?: string
  phone?: string
  email?: string
  sort?: number
  status?: number
  parent_id?: number
  children?: Row[]
}

/** 状态标签映射：后端新增状态值时组件会回落成中性标签并显示原值，不会白屏 */
const statusMap = computed<Record<string, StatusMeta>>(() => ({
  '1': ['success', t('cccms.dept.enabled')],
  '0': ['info', t('cccms.dept.disabled')],
}))

// 表格列文案跟随语言切换，用 computed 包裹
const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'name', label: t('cccms.dept.nameLabel'), minWidth: 200, filter: { type: 'text' } },
  { prop: 'leader', label: t('cccms.dept.leaderLabel'), width: 140, filter: { type: 'text' } },
  { prop: 'phone', label: t('cccms.dept.phoneLabel'), width: 160 },
  { prop: 'email', label: t('cccms.dept.emailLabel'), minWidth: 180 },
  { prop: 'sort', label: t('cccms.dept.sortLabel'), width: 80, align: 'center' },
  {
    prop: 'status',
    label: t('cccms.dept.statusLabel'),
    width: 90,
    align: 'center',
    slot: 'status',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.dept.enabled'), value: 1 },
        { label: t('cccms.dept.disabled'), value: 0 },
      ],
    },
  },
  // 操作列：新增子部门 / 编辑 / 成员 / 删除，中文约 212px
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 215,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
  },
])

const loading = ref(false)
const list = ref<Row[]>([])

/** 上级部门下拉：根节点名称跟随语言切换，用 computed 包裹 */
const parentOptions = computed<Row[]>(() => [{ id: 0, name: t('cccms.dept.topLevel'), children: list.value }])

/* ---- 左侧树：只做定位与筛选，不改动右侧的增删改查 ---- */
/** 当前选中的部门 id，0 = 全部 */
const currentId = ref(0)

/** 左侧树：顶部补一个「全部部门」虚拟节点 */
const treeData = computed<Row[]>(() => [{ id: 0, name: t('cccms.dept.allDepts') }, ...list.value])

/** 部门树查找统一走 utils/tree（原先本文件与 useCategoryTree 各写了一份相同递归） */
function findNode(nodes: Row[], id: number): Row | null {
  return findTreeNode(nodes, (node) => node.id === id)
}

const currentNodeName = computed(() => (currentId.value ? (findNode(list.value, currentId.value)?.name ?? '') : ''))

/* ---- 关键字过滤（前端过滤，不请求接口） ---- */
interface Query {
  name: string
  leader: string
  /** 列头枚举多选，值形如 `1,0` */
  status: string
}

const { query } = useTableFilter<Query>({ initialQuery: { name: '', leader: '', status: '' } })

/** 右侧表格：先按左侧选中节点收窄，再按关键字过滤 */
const tableData = computed<Row[]>(() => {
  // 回收站里是平铺的已删部门，不再按左侧选的部门过滤，否则会看不到一部分
  let scoped = list.value
  if (!recycle.value && currentId.value) {
    const node = findNode(list.value, currentId.value)
    scoped = node ? [node] : []
  }

  const name = query.name.trim().toLowerCase()
  const leader = query.leader.trim().toLowerCase()
  const status = query.status
  if (!name && !leader && !status) {
    return scoped
  }
  return filterTree(scoped, (item) => {
    const hitName = !name || (item.name ?? '').toLowerCase().includes(name)
    const hitLeader = !leader || (item.leader ?? '').toLowerCase().includes(leader)
    return hitName && hitLeader && matchEnum(item.status, status)
  })
})

function onNodeClick(data: Record<string, any>): void {
  currentId.value = Number(data.id ?? 0)
}

// 回收站开关（load() 在本文件末尾首次执行，那时它已初始化）
const { recycle, toggle, onRestore, onForceDelete } = useRecycle('dept', {
  reload: () => load(),
})

async function load(): Promise<void> {
  loading.value = true
  try {
    // trashed=true → 后端返回平铺的已删部门（父节点可能还活着，拼不出完整树）
    list.value = await deptTree(recycle.value)

    // 选中的部门被删掉后，回落到「全部」，避免右侧一直空白
    if (currentId.value && !findNode(list.value, currentId.value)) {
      currentId.value = 0
    }
  } finally {
    loading.value = false
  }
}

/** 用 type 而非 interface：接口没有隐式索引签名，传给 `Record<string, unknown>` 的接口参数会报错 */
type DeptForm = {
  id: number
  parent_id: number
  name: string
  leader: string
  phone: string
  email: string
  sort: number
  status: number
}

const formRef = ref<FormInstance>()

/**
 * 弹窗表单状态机。
 * `empty()` 同时是「重置基准」与「回填白名单」：编辑时行数据里的 `children`
 * 不会被塞进表单，也不会随提交回传给后端。
 */
const {
  visible: formVisible,
  saving,
  form,
  isEdit,
  openCreate,
  openEdit,
  submitForm,
} = useFormDialog<DeptForm>({
  empty: () => ({ id: 0, parent_id: 0, name: '', leader: '', phone: '', email: '', sort: 0, status: 1 }),
  submit: (data) => (data.id ? deptUpdate(data) : deptSave(data)),
  formRef,
  successMessage: () => t('cccms.dept.saveSuccess'),
  onSuccess: load,
})

// 校验提示同样走 i18n：用 computed 保证切换语言后规则文案立即更新
const rules = computed<FormRules>(() => ({
  name: [{ required: true, message: t('cccms.dept.nameRequired'), trigger: 'blur' }],
}))

/** 新增子部门：弹窗里的「上级部门」预置为当前行 */
function createChild(row: Row): void {
  openCreate({ parent_id: row.id })
}

/* ---- 成员 ---- */
const memberOpen = ref(false)
const memberTarget = ref<Row | null>(null)
const memberTitle = computed(() =>
  memberTarget.value ? t('cccms.dept.memberTitle', { name: memberTarget.value.name ?? '' }) : '',
)

function openMembers(row: Row): void {
  memberTarget.value = row
  memberOpen.value = true
}

async function onDelete(id: number): Promise<void> {
  await deptDelete(id)
  ElMessage.success(t('cccms.dept.deleteSuccess'))
  await load()
}

load()
</script>

<style scoped>
.toolbar-tip {
  font-size: 12px;
  color: var(--art-muted);
}
</style>
