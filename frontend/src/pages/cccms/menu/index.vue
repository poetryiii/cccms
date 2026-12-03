<template>
  <div class="art-fill">
    <ArtTable
      :columns="columns"
      :data="tableData"
      :loading="loading"
      :pagination="false"
      :recycle="recycle"
      tree
      :tree-expand="false"
      @refresh="load"
      @restore="onRestore"
      @force-delete="onForceDelete"
    >
      <template #toolbar>
        <el-button v-auth="'cccms:menu:save'" type="primary" @click="openCreate(0)">
          <template #icon><i class="ri-add-line" /></template>
          {{ t('core.common.create') }}
        </el-button>
      </template>

      <template #toolbar-right>
        <RecycleToggle :active="recycle" :label="t('cccms.menu.menuLabel')" @toggle="toggle" />
      </template>

      <template #type="{ row }">
        <el-tag :type="typeTag(row.type)" effect="light">{{ typeText(row.type) }}</el-tag>
      </template>

      <template #node="{ row }">
        <code v-if="row.node" class="node-code">{{ row.node }}</code>
      </template>

      <template #status="{ row }">
        <ArtStatusTag :value="row.status" :map="statusMap" />
      </template>

      <template #action="{ row }">
        <el-button v-if="row.type !== 3" v-auth="'cccms:menu:save'" link type="primary" @click="openCreate(row.id)">
          {{ t('cccms.menu.addChild') }}
        </el-button>
        <!-- 伪「权限按钮」分组不是真实节点，不能编辑 / 删除 -->
        <template v-if="!isButtonGroup(row)">
          <el-button v-auth="'cccms:menu:update'" link type="primary" @click="openEdit(row)">
            {{ t('core.common.edit') }}
          </el-button>
          <el-popconfirm :title="t('cccms.menu.deleteConfirm')" @confirm="onDelete(row.id)">
            <template #reference>
              <el-button v-auth="'cccms:menu:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
            </template>
          </el-popconfirm>
        </template>
      </template>
    </ArtTable>

    <el-dialog
      destroy-on-close
      v-model="formVisible"
      :title="form.id ? t('cccms.menu.editTitle') : t('cccms.menu.createTitle')"
      :close-on-click-modal="false"
    >
      <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.WIDE">
        <el-form-item :label="t('cccms.menu.parentNode')" prop="parent_id">
          <el-tree-select
            v-model="form.parent_id"
            :data="parentOptions"
            :props="{ label: 'title', children: 'children' }"
            node-key="id"
            check-strictly
            :placeholder="t('cccms.menu.top')"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item :label="t('cccms.menu.typeLabel')" prop="type">
          <el-radio-group v-model="form.type">
            <el-radio :value="1">{{ t('cccms.menu.typeDir') }}</el-radio>
            <el-radio :value="2">{{ t('cccms.menu.typeMenu') }}</el-radio>
            <el-radio :value="3">{{ t('cccms.menu.typeButton') }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item :label="t('cccms.menu.name')" prop="title">
          <el-input v-model="form.title" :placeholder="t('cccms.menu.namePlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.menu.node')" prop="node">
          <el-input v-model="form.node" :placeholder="t('cccms.menu.nodePlaceholder')" />
          <div class="form-tip">{{ t('cccms.menu.nodeTip') }}</div>
        </el-form-item>
        <el-form-item v-if="form.type !== 3" :label="t('cccms.menu.path')" prop="path">
          <el-input v-model="form.path" :placeholder="t('cccms.menu.pathPlaceholder')" />
        </el-form-item>
        <el-form-item v-if="form.type === 2" :label="t('cccms.menu.component')" prop="component">
          <el-input v-model="form.component" :placeholder="t('cccms.menu.componentPlaceholder')" />
        </el-form-item>
        <el-form-item v-if="form.type !== 3" :label="t('cccms.menu.icon')" prop="icon">
          <ArtIconPicker v-model="form.icon" :placeholder="t('cccms.menu.iconPlaceholder')" />
        </el-form-item>
        <el-form-item :label="t('cccms.menu.sort')" prop="sort">
          <el-input-number v-model="form.sort" :min="0" />
        </el-form-item>
        <el-form-item :label="t('cccms.menu.status')" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio :value="1">{{ t('cccms.menu.shown') }}</el-radio>
            <el-radio :value="0">{{ t('cccms.menu.hidden') }}</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="formVisible = false">{{ t('core.common.cancel') }}</el-button>
        <el-button type="primary" :loading="saving" @click="submitForm">{{ t('core.common.confirm') }}</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:menu' })

import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import ArtIconPicker from '@/components/core/ArtIconPicker.vue'
import ArtStatusTag, { type StatusMeta } from '@/components/core/ArtStatusTag.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import { useRecycle } from '@/composables/useRecycle'
import { useTableFilter } from '@/composables/useTable'
import { menuDelete, menuSave, menuTree, menuUpdate } from '@/api/menu'
import { currentLocale } from '@/locales'
import type { MenuNode } from '@/api/types'
import type { ArtTableColumn } from '@/types/table'
import { filterTree, groupTreeByType, matchEnum } from '@/utils/tree'
import { FORM_LABEL_WIDTH } from '@/utils/form'

const { t } = useI18n({ useScope: 'global' })

/** 显示状态标签映射 */
const statusMap = computed<Record<string, StatusMeta>>(() => ({
  '1': ['success', t('cccms.menu.shown')],
  '0': ['info', t('cccms.menu.hidden')],
}))

/** 类型枚举：值是 i18n key，渲染处翻译 */
const typeTextMap: Record<number, string> = {
  1: 'cccms.menu.typeDir',
  2: 'cccms.menu.typeMenu',
  3: 'cccms.menu.typeButton',
}
const typeTagMap: Record<number, 'primary' | 'success' | 'warning'> = {
  1: 'primary',
  2: 'success',
  3: 'warning',
}

const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'title', label: t('cccms.menu.name'), minWidth: 200, filter: { type: 'text' } },
  {
    prop: 'type',
    label: t('cccms.menu.typeLabel'),
    width: 90,
    align: 'center',
    slot: 'type',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.menu.typeDir'), value: 1 },
        { label: t('cccms.menu.typeMenu'), value: 2 },
        { label: t('cccms.menu.typeButton'), value: 3 },
      ],
    },
  },
  { prop: 'node', label: t('cccms.menu.node'), minWidth: 190, slot: 'node', filter: { type: 'text' } },
  { prop: 'path', label: t('cccms.menu.path'), width: 160 },
  { prop: 'component', label: t('cccms.menu.component'), width: 190 },
  { prop: 'sort', label: t('cccms.menu.sort'), width: 80, align: 'center' },
  {
    prop: 'status',
    label: t('cccms.menu.status'),
    width: 90,
    align: 'center',
    slot: 'status',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.menu.shown'), value: 1 },
        { label: t('cccms.menu.hidden'), value: 0 },
      ],
    },
  },
  // 操作列：新增子项 / 编辑 / 删除，中文约 160px
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 170,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
  },
])

const loading = ref(false)
const list = ref<MenuNode[]>([])
const parentOptions = ref<MenuNode[]>([])

/* ---- 关键字过滤（前端过滤，不请求接口） ---- */
interface Query {
  title: string
  node: string
  /** 列头枚举多选，值形如 `1,2` */
  type: string
  /** 列头枚举多选，值形如 `1,0` */
  status: string
}

const { query } = useTableFilter<Query>({ initialQuery: { title: '', node: '', type: '', status: '' } })

const tableData = computed<MenuNode[]>(() => {
  const title = query.title.trim().toLowerCase()
  const node = query.node.trim().toLowerCase()
  const type = query.type
  const status = query.status
  if (!title && !node && !type && !status) {
    return groupButtons(list.value)
  }
  return groupButtons(
    filterTree(list.value, (item) => {
      const hitTitle = !title || item.title.toLowerCase().includes(title)
      const hitNode = !node || item.node.toLowerCase().includes(node)
      return hitTitle && hitNode && matchEnum(item.type, type) && matchEnum(item.status, status)
    }),
  )
})

/**
 * 伪「权限按钮」分组的 id：真实菜单 id 是自增正数，负数不会撞车。
 */
const BUTTON_GROUP_ID_BASE = -1_000_000

/** 该行是不是伪分组（不是库里的节点，不能编辑 / 删除） */
const isButtonGroup = (row: MenuNode): boolean => row.id <= BUTTON_GROUP_ID_BASE

/**
 * 把「和菜单混在同一层的权限按钮」收进一个伪分组，分组本身默认收起。
 *
 * 树表没法「只展开一半」：一行一旦展开，`children` 全都会露出来。而 `系统设置`
 * 这类目录下既有菜单、又挂着全局按钮（`RecycleController` 用
 * `#[Permission(group: 'cccms:setting')]` 直接挂在目录上，见库里
 * 「恢复回收站数据 / 彻底删除回收站数据」），于是「默认展开到菜单」与
 * 「按钮不露出来」无法同时成立。
 *
 * 折中：混装节点的按钮抽成一个伪子节点「权限按钮（N）」，目录展开只看得到菜单，
 * 想管按钮点一下这个分组即可。全部子节点都是按钮的节点不再包一层 —— 它本来就会收起。
 */
function groupButtons(nodes: MenuNode[]): MenuNode[] {
  return groupTreeByType(nodes, 3, (parent, buttons) => ({
    id: BUTTON_GROUP_ID_BASE - Number(parent.id),
    parent_id: Number(parent.id),
    type: 3,
    title: t('cccms.menu.buttonGroup', { count: buttons.length }),
    path: '',
    component: '',
    icon: '',
    sort: 0,
    node: '',
    status: 1,
    children: buttons,
  }))
}

const typeText = (type: number): string => (typeTextMap[type] ? t(typeTextMap[type]) : '-')
const typeTag = (type: number): 'primary' | 'success' | 'warning' => typeTagMap[type] ?? 'primary'

/*
 * 树表**默认全部收起**（`:tree-expand="false"`）：一屏铺开几百个节点既慢又难定位，
 * 需要看下级时点行首的展开箭头即可。回收站那类挂在目录下的按钮也因此不会直接露出来。
 */

// 回收站开关（load() 在本文件末尾首次执行，那时它已初始化）
const { recycle, toggle, onRestore, onForceDelete } = useRecycle('menu', {
  reload: () => load(),
})

async function load(): Promise<void> {
  loading.value = true
  try {
    // trashed=true → 后端返回平铺的已删节点（含隐藏节点），恢复后父子关系自动接上
    list.value = await menuTree(recycle.value)
    parentOptions.value = [
      {
        id: 0,
        parent_id: 0,
        type: 1,
        title: t('cccms.menu.top'),
        path: '',
        component: '',
        icon: '',
        sort: 0,
        node: '',
        status: 1,
        children: list.value,
      },
    ]
  } finally {
    loading.value = false
  }
}

/**
 * 语言切换后只刷新菜单标题。
 *
 * 标题是后端按 `Accept-Language` 翻译后下发的（`MenuLogic::localizeTitles()`），
 * 不跟着前端 i18n 变，必须重新拉一次。
 *
 * 刻意**不调 `load()`**：它会整体替换 `list`，ArtTable 的树形展开状态与列头筛选
 * 会被一并重置；原地改 `title` 则完全不动表格状态。弹窗里正在编辑的 `form` 是
 * 独立副本，也不受影响。
 */
async function relocalize(): Promise<void> {
  try {
    const fresh = await menuTree(recycle.value)
    const titles = new Map<number, string>()

    const collect = (nodes: MenuNode[]): void => {
      nodes.forEach((node) => {
        titles.set(node.id, node.title)
        if (node.children?.length) {
          collect(node.children)
        }
      })
    }
    collect(fresh)

    const apply = (nodes: MenuNode[]): void => {
      nodes.forEach((node) => {
        const title = titles.get(node.id)
        if (title !== undefined) {
          node.title = title
        }
        if (node.children?.length) {
          apply(node.children)
        }
      })
    }
    apply(list.value)

    // 上级选择器里那条「顶级」是前端 t() 出来的快照，也要跟着换
    const top = parentOptions.value[0]
    if (top) {
      top.title = t('cccms.menu.top')
    }
  } catch {
    // 切语言的附带刷新失败不该打断页面：标题短暂不一致好过弹一个错误框
  }
}

watch(currentLocale, () => {
  void relocalize()
})

const formRef = ref<FormInstance>()
const formVisible = ref(false)
const saving = ref(false)

const emptyForm = {
  id: 0,
  parent_id: 0,
  type: 2,
  title: '',
  node: '',
  path: '',
  component: '',
  icon: '',
  sort: 0,
  status: 1,
}
const form = reactive({ ...emptyForm })

const rules = computed<FormRules>(() => ({
  title: [{ required: true, message: t('cccms.menu.nameRequired'), trigger: 'blur' }],
  node: [{ required: true, message: t('cccms.menu.nodeRequired'), trigger: 'blur' }],
}))

function openCreate(parentId: number): void {
  Object.assign(form, emptyForm, { parent_id: parentId })
  formVisible.value = true
}

function openEdit(record: MenuNode): void {
  Object.assign(form, emptyForm, record)
  formVisible.value = true
}

async function submitForm(): Promise<void> {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) {
    return
  }
  saving.value = true
  try {
    if (form.id) {
      await menuUpdate({ ...form })
    } else {
      await menuSave({ ...form })
    }
    ElMessage.success(t('cccms.menu.saveSuccess'))
    formVisible.value = false
    await load()
  } finally {
    saving.value = false
  }
}

async function onDelete(id: number): Promise<void> {
  await menuDelete(id)
  ElMessage.success(t('cccms.menu.deleteSuccess'))
  await load()
}

load()
</script>

<style scoped>
.toolbar-tip {
  font-size: 12px;
  color: var(--art-muted);
}

.node-code {
  padding: 1px 6px;
  font-family: Consolas, Monaco, monospace;
  font-size: 12px;
  color: var(--art-sub);
  background: var(--art-hover-bg);
  border-radius: 4px;
}

.form-tip {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
}
</style>
