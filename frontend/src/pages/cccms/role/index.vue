<template>
  <div class="art-fill">
    <ArtSplitView aside-width="240px">
      <template #aside>
        <ArtTreePanel
          :title="t('cccms.role.treeTitle')"
          :data="treeData"
          :current-key="currentId"
          @node-click="onNodeClick"
        />
      </template>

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
          <el-button v-auth="'cccms:role:save'" type="primary" @click="openCreate"
            ><template #icon><i class="ri-add-line" /></template>
            {{ t('core.common.create') }}
          </el-button>
          <el-button v-auth="'cccms:role:compare'" @click="compareOpen = true">
            {{ t('cccms.role.compare') }}
          </el-button>
          <el-tag v-if="currentId" type="info" closable @close="clearNode">
            {{ t('cccms.role.onlyView', { name: currentNodeName }) }}
          </el-tag>
        </template>

        <template #toolbar-right>
          <RecycleToggle :active="recycle" :label="t('cccms.role.entityLabel')" @toggle="toggle" />
        </template>

        <template #parent="{ row }">
          {{ row.parent_id ? roleName(row.parent_id) : t('cccms.role.topRole') }}
        </template>

        <template #scope="{ row }">
          <el-tag effect="plain">{{ scopeText(row.data_scope) }}</el-tag>
        </template>

        <template #readonly="{ row }">
          <el-tag v-if="row.is_readonly === 1 || row.is_readonly === '1'" type="warning" effect="plain">
            {{ t('cccms.role.readonly') }}
          </el-tag>
        </template>

        <template #status="{ row }">
          <ArtStatusTag :value="row.status" :map="statusMap" />
        </template>

        <template #action="{ row }">
          <el-button v-auth="'cccms:role:update'" link type="primary" @click="openEdit(row)">
            {{ t('core.common.edit') }}
          </el-button>
          <el-button v-auth="'cccms:role:member'" link type="primary" @click="openMembers(row)">
            {{ t('core.common.member.title') }}
          </el-button>
          <el-button v-auth="'cccms:role:resource'" link type="primary" @click="openResource(row)">
            {{ t('cccms.role.resource') }}
          </el-button>
          <el-button v-auth="'cccms:role:grant_log'" link type="primary" @click="openGrantLogs(row)">
            {{ t('cccms.role.grantLog') }}
          </el-button>
          <el-popconfirm :title="t('cccms.role.confirmDelete')" @confirm="onDelete(row.id)">
            <template #reference>
              <el-button v-auth="'cccms:role:delete'" link type="danger">{{ t('core.common.delete') }}</el-button>
            </template>
          </el-popconfirm>
        </template>
      </ArtTable>
    </ArtSplitView>

    <!--
      角色表单用抽屉而不是弹窗：字段本来就有 8 项，再加一棵权限树，
      弹窗高度受限时权限树只分到 240px，勾选过程几乎全程在滚。
      抽屉撑满视口高度，底部按钮固定在 footer 槽里，滚动的只有表单主体。
    -->
    <el-drawer
      v-model="formVisible"
      :title="form.id ? t('cccms.role.editRole') : t('cccms.role.createRole')"
      :size="formPanelSize"
      :direction="formDrawerDirection"
      :resizable="!isMobile"
      :close-on-click-modal="false"
      :before-close="handleFormClose"
      destroy-on-close
      class="role-form-drawer"
    >
      <div class="drawer-body">
        <!--
          保存成功但体检发现问题时，抽屉不关，提示留在原地。
          关掉抽屉再弹一个提示，人就看不出"该改哪一处"了。
        -->
        <el-alert
          v-if="healthWarnings.length"
          class="health-alert"
          type="warning"
          show-icon
          :title="t('cccms.role.healthTitle')"
          @close="healthWarnings = []"
        >
          <ul class="health-list">
            <li v-for="(item, index) in healthWarnings" :key="index">{{ item }}</li>
          </ul>
        </el-alert>
        <el-form ref="formRef" :model="form" :rules="rules" :label-width="FORM_LABEL_WIDTH.BASE">
          <!--
            新建时先问「照谁抄」：从零勾 250 个节点是这件事最耗人的一步，
            而这个角色通常是「某个现有角色改两下」。编辑态不显示（改自己不需要源）。
          -->
          <el-form-item v-if="!form.id" :label="t('cccms.role.copyFrom')">
            <el-select
              v-model="copyFromId"
              clearable
              :placeholder="t('cccms.role.copyFromPlaceholder')"
              style="width: 100%"
              @change="applyCopySource"
            >
              <el-option v-for="r in parentOptions" :key="r.id" :label="r.name" :value="r.id" />
            </el-select>
            <div class="form-tip">{{ t('cccms.role.copyFromTip') }}</div>
          </el-form-item>
          <el-form-item :label="t('cccms.role.name')" prop="name">
            <el-input v-model="form.name" :placeholder="t('cccms.role.nameRequired')" />
          </el-form-item>
          <el-form-item :label="t('cccms.role.code')" prop="code">
            <el-input
              v-model="form.code"
              :disabled="form.code === 'super_admin'"
              :placeholder="t('cccms.role.codePlaceholder')"
            />
          </el-form-item>
          <el-form-item :label="t('cccms.role.parent')" prop="parent_id">
            <el-select v-model="form.parent_id" :placeholder="t('cccms.role.topRole')" style="width: 100%">
              <el-option :label="t('cccms.role.noneTop')" :value="0" />
              <el-option
                v-for="r in parentOptions"
                :key="r.id"
                :label="r.name"
                :value="r.id"
                :disabled="r.id === form.id"
              />
            </el-select>
            <div class="form-tip">{{ t('cccms.role.parentTip') }}</div>
          </el-form-item>
          <el-form-item :label="t('cccms.role.dataScope')" prop="data_scope">
            <el-select v-model="form.data_scope" style="width: 100%">
              <el-option :label="t('cccms.role.scopeAll')" :value="1" />
              <el-option :label="t('cccms.role.scopeDeptAndBelow')" :value="2" />
              <el-option :label="t('cccms.role.scopeDept')" :value="3" />
              <el-option :label="t('cccms.role.scopeSelf')" :value="4" />
              <el-option :label="t('cccms.role.scopeCustom')" :value="5" />
            </el-select>
            <div class="form-tip">{{ t('cccms.role.scopeTip') }}</div>
          </el-form-item>
          <!--
            按模块档位：不再让人手写 JSON（键写错只在保存时被后端拒），
            改成「模块 + 档位」两列，空列表 = 不覆盖。
          -->
          <el-form-item :label="t('cccms.role.scopeMap')">
            <div class="scope-map">
              <div v-for="(row, index) in scopeMapRows" :key="index" class="scope-map-row">
                <el-input
                  v-model="row.module"
                  :placeholder="t('cccms.role.scopeMapKeyPlaceholder')"
                  class="scope-map-key"
                />
                <el-select v-model="row.scope" class="scope-map-value">
                  <el-option :label="t('cccms.role.scopeAll')" :value="1" />
                  <el-option :label="t('cccms.role.scopeDeptAndBelow')" :value="2" />
                  <el-option :label="t('cccms.role.scopeDept')" :value="3" />
                  <el-option :label="t('cccms.role.scopeSelf')" :value="4" />
                  <el-option :label="t('cccms.role.scopeCustom')" :value="5" />
                </el-select>
                <el-button link type="danger" @click="removeScopeMapRow(index)">
                  {{ t('core.common.delete') }}
                </el-button>
              </div>
              <el-button size="small" @click="addScopeMapRow">{{ t('cccms.role.scopeMapAdd') }}</el-button>
              <div class="form-tip">{{ t('cccms.role.scopeMapTip') }}</div>
            </div>
          </el-form-item>
          <el-form-item :label="t('cccms.role.readonly')">
            <el-switch v-model="form.is_readonly" :active-value="1" :inactive-value="0" />
            <span class="form-tip form-tip-inline">{{ t('cccms.role.readonlyTip') }}</span>
          </el-form-item>
          <el-form-item :label="t('cccms.role.status')" prop="status">
            <el-radio-group v-model="form.status">
              <el-radio :value="1">{{ t('cccms.role.enabled') }}</el-radio>
              <el-radio :value="0">{{ t('cccms.role.disabled') }}</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item :label="t('cccms.role.permNodes')">
            <div class="node-panel">
              <!--
                按模块定档：一屏 250 个勾选框靠这个从「逐个点」变成「选档位」。
                授权仍按最细节点存储，特殊组合展开下面的按钮树微调即可。
              -->
              <div v-if="moduleGroups.length" class="tier-panel">
                <div class="tier-head">
                  <div class="tier-head-text">
                    <span class="tier-title">{{ t('cccms.role.tierTitle') }}</span>
                    <span class="tier-tip">{{ t('cccms.role.tierTip') }}</span>
                  </div>
                  <el-input
                    v-model="tierKeyword"
                    class="tier-filter"
                    size="small"
                    clearable
                    :placeholder="t('cccms.role.tierFilter')"
                  >
                    <template #prefix><i class="ri-search-line" /></template>
                  </el-input>
                </div>

                <!--
                  表格式排版：模块名 / 档位 / 清空 三列定宽，几十个模块一路看下来按钮不会左右跳。
                  「自定义 / 未授权」标签放在名字后面（名字列可伸缩），标签出现或消失也不挤动档位列。
                -->
                <div class="tier-list">
                  <div class="tier-row tier-row-head">
                    <span>{{ t('cccms.role.tierModule') }}</span>
                    <span class="tier-row-level">{{ t('cccms.role.tierLevel') }}</span>
                    <span />
                  </div>
                  <div v-for="row in visibleTierRows" :key="row.group.key" class="tier-row">
                    <span class="tier-cell-name">
                      <span class="tier-name" :title="row.group.title">{{ row.group.title }}</span>
                      <el-tag v-if="row.state === 'custom'" size="small" type="warning" effect="plain">
                        {{ t('cccms.role.tierCustom') }}
                      </el-tag>
                      <el-tag v-else-if="row.state === ''" size="small" type="info" effect="plain">
                        {{ t('cccms.role.tierNone') }}
                      </el-tag>
                    </span>
                    <el-radio-group
                      class="tier-level"
                      size="small"
                      :model-value="row.state"
                      @change="(value: string | number | boolean) => applyTier(row.group, value)"
                    >
                      <el-radio-button value="read">{{ t('cccms.role.tierRead') }}</el-radio-button>
                      <el-radio-button value="write">{{ t('cccms.role.tierWrite') }}</el-radio-button>
                      <el-radio-button value="manage">{{ t('cccms.role.tierManage') }}</el-radio-button>
                    </el-radio-group>
                    <!-- 清空做成动作而不是第四个选项：未授权的模块不该看起来像「已选了清空」 -->
                    <el-button
                      class="tier-clear"
                      link
                      type="danger"
                      size="small"
                      :disabled="row.state === ''"
                      @click="applyTier(row.group, '')"
                    >
                      {{ t('cccms.role.tierClear') }}
                    </el-button>
                  </div>
                  <div v-if="!visibleTierRows.length" class="tier-empty">
                    {{ t('cccms.role.tierFilterEmpty') }}
                  </div>
                </div>
              </div>

              <!-- 档位只管「一次勾哪些」；具体节点仍然在下面这棵树里看与微调 -->
              <div class="node-tree-head">
                <span class="node-tree-title">{{ t('cccms.role.tierTreeTitle') }}</span>
                <div class="node-tree-tools">
                  <el-button size="small" text @click="toggleExpandAll">
                    {{ expandAll ? t('cccms.role.collapseAll') : t('cccms.role.expandAll') }}
                  </el-button>
                  <el-button size="small" text @click="checkAllNodes">{{ t('cccms.role.selectAll') }}</el-button>
                  <el-button size="small" text @click="clearAllNodes">{{ t('cccms.role.clear') }}</el-button>
                </div>
              </div>

              <el-tree
                :key="treeKey"
                ref="treeRef"
                class="node-tree"
                :data="menuTreeData"
                :props="{ label: 'title', children: 'children' }"
                node-key="node"
                show-checkbox
                :default-expand-all="expandAll"
                @check="syncChecked"
              >
                <!--
                  高危节点挂一个问号：授权时最怕「不知道勾了会怎样」。
                  文案由后端按权限点下发（有登记才显示），不在前端硬编码。
                -->
                <template #default="{ data }">
                  <span class="node-label">
                    <span>{{ data.title }}</span>
                    <el-tooltip v-if="data.hint" :content="data.hint" placement="right" :show-after="200">
                      <!-- 不能触发树节点的勾选：点问号只看说明 -->
                      <i class="ri-question-line node-hint" @click.stop />
                    </el-tooltip>
                  </span>
                </template>
              </el-tree>
            </div>
          </el-form-item>
        </el-form>
      </div>
      <template #footer>
        <div class="drawer-footer">
          <el-button @click="formVisible = false">{{ t('core.common.cancel') }}</el-button>
          <el-button type="primary" :loading="saving" @click="submitForm">
            {{ t('core.common.confirm') }}
          </el-button>
        </div>
      </template>
    </el-drawer>

    <!-- 业务资源授权：角色 → 具体账户 / 链接 / 企业白名单 -->
    <el-dialog
      v-model="resourceVisible"
      :title="t('cccms.role.resourceTitle', { name: resourceTarget?.name ?? '' })"
      :close-on-click-modal="false"
      destroy-on-close
    >
      <el-form :label-width="FORM_LABEL_WIDTH.WIDE">
        <el-form-item :label="t('cccms.role.resourceType')">
          <el-select v-model="resourceType" style="width: 100%" @change="loadResource">
            <el-option v-for="o in resourceTypes" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
          <div v-if="!resourceTypes.length" class="form-tip">{{ t('cccms.role.resourceNoType') }}</div>
        </el-form-item>
        <el-form-item :label="t('cccms.role.resourceIds')">
          <!--
            类型与候选都由插件提供（db/role_resource.php）：
            有 provider → 远程搜索多选；没有 → 退回手输 ID，不在这里猜业务。
          -->
          <el-select
            v-if="resourceRemote"
            v-model="resourceIds"
            multiple
            filterable
            remote
            reserve-keyword
            :remote-method="searchResource"
            :loading="resourceLoading"
            :placeholder="t('cccms.role.resourceSearchPlaceholder')"
            style="width: 100%"
          >
            <el-option v-for="o in resourceOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
          <el-input
            v-else
            v-model="resourceIdsText"
            type="textarea"
            :rows="8"
            :placeholder="t('cccms.role.resourceIdsPlaceholder')"
          />
          <div class="form-tip">
            {{ resourceRemote ? t('cccms.role.resourceSelectTip') : t('cccms.role.resourceTip') }}
          </div>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="resourceVisible = false">{{ t('core.common.cancel') }}</el-button>
        <el-button
          v-auth="'cccms:role:resource_save'"
          type="primary"
          :loading="resourceSaving"
          :disabled="!resourceType"
          @click="saveResource"
        >
          {{ t('core.common.confirm') }}
        </el-button>
      </template>
    </el-dialog>

    <!-- 成员抽屉：增量增删，不影响成员原有的其它角色 -->
    <ArtMemberDrawer
      v-model:open="memberOpen"
      :target-id="memberTarget?.id ?? 0"
      :title="memberTitle"
      :list-api="roleUsers"
      :candidates-api="roleUserCandidates"
      :add-api="roleUsersAdd"
      :remove-api="roleUsersRemove"
      add-auth="cccms:role:member_add"
      remove-auth="cccms:role:member_remove"
    />

    <!-- 授权变更流水：只读时间轴，逐节点记录授予 / 收回 / 改档位 -->
    <RoleGrantLogDrawer
      v-model:open="grantLogOpen"
      :role-id="grantLogTarget?.id ?? 0"
      :role-name="grantLogTarget?.name ?? ''"
    />

    <!-- 权限对比：选两个角色，列出有效权限差异（只读） -->
    <RoleCompareDialog v-model:open="compareOpen" :roles="parentOptions" />
  </div>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:role' })

import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, ElMessageBox, ElTree, type FormInstance, type FormRules } from 'element-plus'
import ArtSplitView from '@/components/core/ArtSplitView.vue'
import ArtStatusTag, { type StatusMeta } from '@/components/core/ArtStatusTag.vue'
import ArtTable from '@/components/core/ArtTable.vue'
import { useFormDialog } from '@/composables/useFormDialog'
import { useBreakpoint } from '@/composables/useBreakpoint'
import RecycleToggle from '@/components/core/RecycleToggle.vue'
import { useRecycle } from '@/composables/useRecycle'
import ArtTreePanel from '@/components/core/ArtTreePanel.vue'
import ArtMemberDrawer from '@/components/core/ArtMemberDrawer.vue'
import RoleGrantLogDrawer from './parts/grant-log-drawer.vue'
import RoleCompareDialog from './parts/compare-dialog.vue'
import { useTable } from '@/composables/useTable'
import {
  roleDelete,
  roleList,
  roleRead,
  roleSave,
  roleTree,
  roleUpdate,
  roleUserCandidates,
  roleUsers,
  roleUsersAdd,
  roleUsersRemove,
  roleResourceIndex,
  roleResourceSave,
  type ResourceOption,
  type ResourceType,
} from '@/api/role'
import { menuTree } from '@/api/menu'
import { currentLocale } from '@/locales'
import type { MenuNode } from '@/api/types'
import type { ArtTableColumn } from '@/types/table'
import { FORM_LABEL_WIDTH } from '@/utils/form'
import {
  buildModuleGroups,
  moduleState,
  tierKeys,
  type ModuleGroup,
  type ModuleState,
  type NodeTier,
} from '@/utils/roleTier'

const { t } = useI18n({ useScope: 'global' })

/**
 * 角色抽屉尺寸：桌面 760px（左侧字段 + 整棵权限树都放得下），
 * 手机铺满并从底部弹出。断点与 ArtMemberDrawer 同源，改只改 useBreakpoint。
 * 桌面允许拖拽边缘调宽（权限树长的时候常要再宽一截），手机端关掉。
 */
const { isMobile, drawerSize, drawerDirection } = useBreakpoint()
const formPanelSize = drawerSize('760px')
const formDrawerDirection = drawerDirection

/** 状态标签映射：后端新增状态值时组件回落成中性标签并显示原值 */
const statusMap = computed<Record<string, StatusMeta>>(() => ({
  '1': ['success', t('cccms.role.enabled')],
  '0': ['info', t('cccms.role.disabled')],
}))

interface Row {
  id: number
  name?: string
  code?: string
  parent_id?: number
  data_scope?: number
  is_readonly?: number | string
  status?: number
  [key: string]: unknown
}

interface Query {
  name: string
  /** 列头枚举多选，值形如 `1,0` */
  data_scope: string
  /** 列头枚举多选，值形如 `1,0` */
  status: string
}

const scopeTextMap = computed<Record<number, string>>(() => ({
  1: t('cccms.role.scopeAll'),
  2: t('cccms.role.scopeDeptAndBelow'),
  3: t('cccms.role.scopeDept'),
  4: t('cccms.role.scopeSelf'),
  5: t('cccms.role.scopeCustomShort'),
}))

const columns = computed<ArtTableColumn[]>(() => [
  { prop: 'id', label: 'ID', width: 76 },
  { prop: 'name', label: t('cccms.role.name'), minWidth: 150, filter: { type: 'text' } },
  { prop: 'code', label: t('cccms.role.code'), minWidth: 150 },
  { prop: 'parent_id', label: t('cccms.role.parent'), width: 130, slot: 'parent' },
  {
    prop: 'data_scope',
    label: t('cccms.role.dataScope'),
    width: 140,
    align: 'center',
    slot: 'scope',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.role.scopeAll'), value: 1 },
        { label: t('cccms.role.scopeDeptAndBelow'), value: 2 },
        { label: t('cccms.role.scopeDept'), value: 3 },
        { label: t('cccms.role.scopeSelf'), value: 4 },
        { label: t('cccms.role.scopeCustom'), value: 5 },
      ],
    },
  },
  {
    prop: 'is_readonly',
    label: t('cccms.role.readonly'),
    width: 90,
    align: 'center',
    slot: 'readonly',
  },
  {
    prop: 'status',
    label: t('cccms.role.status'),
    width: 90,
    align: 'center',
    slot: 'status',
    filter: {
      type: 'enum',
      options: [
        { label: t('cccms.role.enabled'), value: 1 },
        { label: t('cccms.role.disabled'), value: 0 },
      ],
    },
  },
  // 操作列：编辑 / 成员 / 资源授权 / 授权流水 / 删除
  {
    prop: 'action',
    label: t('core.table.action'),
    width: 300,
    align: 'center',
    fixed: 'right',
    slot: 'action',
    lockVisible: true,
  },
])

/* ---- 左侧树：选中节点后仅列出该角色及其下级 ---- */
/** 0 = 全部 */
const currentId = ref(0)

// 回收站开关：必须在 useTable 之前（列表闭包在 setup 阶段就会执行一次）
const { recycle, toggle, onRestore, onForceDelete } = useRecycle('role', {
  reload: () => load(),
})

const { list, loading, total, page, limit, load, search, onPageChange, onLimitChange } = useTable<Row, Query>({
  // node_id 在请求时注入，这样「重置」只清查询条件，不会意外丢掉树上的筛选
  api: (params) => roleList({ ...params, node_id: currentId.value || undefined, trashed: recycle.value ? 1 : 0 }),
  initialQuery: { name: '', data_scope: '', status: '' },
})

const roleTreeData = ref<Row[]>([])
const treeData = computed<Row[]>(() => [{ id: 0, name: t('cccms.role.allRoles') }, ...roleTreeData.value])
const currentNodeName = computed(() =>
  currentId.value ? (flatten(roleTreeData.value).find((r) => r.id === currentId.value)?.name ?? '') : '',
)

function onNodeClick(data: Record<string, any>): void {
  currentId.value = Number(data.id ?? 0)
  search()
}

function clearNode(): void {
  currentId.value = 0
  search()
}

/* ---- 下拉与权限树 ---- */
const parentOptions = ref<Row[]>([])
const menuTreeData = ref<MenuNode[]>([])
const expandAll = ref(false)
/** 用于强制重挂载 el-tree（它的 default-expand-all 只在初始化生效） */
const treeKey = ref(0)
const treeRef = ref<InstanceType<typeof ElTree>>()

/* ---- 按模块定档（只影响「一点勾哪些框」，授权仍按最细节点存） ---- */
/** el-tree 的勾选状态不是响应式的，只能自己存一份给模块面板用 */
const checkedKeys = ref<string[]>([])
const checkedSet = computed(() => new Set(checkedKeys.value))
const moduleGroups = computed(() => buildModuleGroups(menuTreeData.value))

/** 档位面板的一行：模块 + 它当前落在哪一档（custom = 手动微调过） */
interface TierRow {
  group: ModuleGroup
  state: ModuleState
}

const tierRows = computed<TierRow[]>(() =>
  moduleGroups.value.map((group) => ({ group, state: moduleState(group, checkedSet.value) })),
)

/** 模块筛选：模块多起来之后，滚动里找一个模块比筛一次慢得多 */
const tierKeyword = ref('')

const visibleTierRows = computed<TierRow[]>(() => {
  const keyword = tierKeyword.value.trim().toLowerCase()
  if (!keyword) {
    return tierRows.value
  }
  return tierRows.value.filter(
    (row) => row.group.title.toLowerCase().includes(keyword) || row.group.key.toLowerCase().includes(keyword),
  )
})

function syncChecked(): void {
  checkedKeys.value = (treeRef.value?.getCheckedKeys() ?? []) as string[]
}

/**
 * 按 key 逐个勾选/取消。
 *
 * `el-tree.setChecked()` **只认单个 key**：传数组会被当成对象去取 `data.node`，
 * 取不到就静默返回 —— 整个模块的按钮一个都不会变，档位按钮看着就像「点不动」。
 *
 * `deep = false`：不级联子节点，否则勾模块菜单会把所有按钮一起带上。
 */
function setNodesChecked(keys: string | string[], checked: boolean): void {
  const tree = treeRef.value
  if (!tree) {
    return
  }
  for (const key of Array.isArray(keys) ? keys : [keys]) {
    tree.setChecked(key, checked, false)
  }
}

/**
 * 应用档位：先清空本模块的按钮再按档位勾 —— 档位是「设定」而不是「叠加」，
 * 否则从全管切到只读时，删除按钮会留在勾选状态里。
 *
 * 菜单节点最后单独设置：勾按钮会级联把父节点改成半选，先设菜单会被改回去。
 */
function applyTier(group: ModuleGroup, value: string | number | boolean): void {
  const tier = String(value) as NodeTier | ''

  setNodesChecked([...group.read, ...group.write, ...group.manage], false)
  if (tier !== '') {
    setNodesChecked(tierKeys(group, tier), true)
  }
  setNodesChecked(group.menu, tier !== '')

  syncChecked()
}

const scopeText = (value?: number): string => scopeTextMap.value[Number(value ?? 0)] ?? '-'
// 接口的 bigint 列可能是字符串：这里统一按数字比对，否则父角色列会显示成 '-'
const roleName = (id?: number): string => parentOptions.value.find((r) => Number(r.id) === Number(id ?? 0))?.name ?? '-'

/** 树节点里的 id / parent_id 归一到 number（el-select 的 value 与之比较才能命中） */
function normalizeRoleIds(nodes: Row[]): Row[] {
  return nodes.map((node) => {
    const children = (node as { children?: Row[] }).children
    return {
      ...node,
      id: Number(node.id ?? 0),
      parent_id: Number(node.parent_id ?? 0),
      ...(children?.length ? { children: normalizeRoleIds(children) } : {}),
    }
  })
}

function flatten(tree: Row[]): Row[] {
  const out: Row[] = []
  const walk = (nodes: Row[]) => {
    for (const n of nodes) {
      out.push(n)
      const children = (n as { children?: Row[] }).children
      if (children?.length) {
        walk(children)
      }
    }
  }
  walk(tree)
  return out
}

async function loadOptions(): Promise<void> {
  const [roles, menus] = await Promise.all([roleTree(), menuTree()])
  roleTreeData.value = normalizeRoleIds(roles)
  parentOptions.value = flatten(roleTreeData.value)
  menuTreeData.value = menus
}

/* ---- 表单 ---- */
const formRef = ref<FormInstance>()

const rules = computed<FormRules>(() => ({
  name: [{ required: true, message: t('cccms.role.nameRequired'), trigger: 'blur' }],
  code: [{ required: true, message: t('cccms.role.codeRequired'), trigger: 'blur' }],
}))

/** 「按模块档位」编辑行：模块键（表名 / 前缀*）+ 档位 */
interface ScopeMapRow {
  module: string
  scope: number
}

const scopeMapRows = ref<ScopeMapRow[]>([])

function addScopeMapRow(): void {
  scopeMapRows.value.push({ module: '', scope: 1 })
}

function removeScopeMapRow(index: number): void {
  scopeMapRows.value.splice(index, 1)
}

/** 新建时的「照哪个角色抄」；空串 = 不抄，从零开始 */
const copyFromId = ref<number | ''>('')

/** 保存后的授权体检提示；非空时抽屉不关，就地展示 */
const healthWarnings = ref<string[]>([])

/**
 * 角色表单：详情要单独拉（列表行没有 `own`），提交体要现场取树的勾选，
 * 所以用 `read` + `afterOpen` + 自定义 `submit`，其余（校验、loading、关闭、刷新）交给 useFormDialog。
 */
const {
  visible: formVisible,
  saving,
  form,
  openCreate: openRoleCreate,
  openEdit: openRoleEdit,
  submitForm,
} = useFormDialog<{
  id: number
  name: string
  code: string
  parent_id: number
  data_scope: number
  /** 按模块档位：接口下发的是对象（null / 空对象 = 不覆盖）；表单里由 scopeMapRows 编辑 */
  data_scope_map: Record<string, number> | null
  is_readonly: number
  status: number
  nodes: string[]
  /**
   * 只读回显：本角色自身拥有的节点。
   *
   * **必须出现在 empty() 里**：useFormDialog 的回填白名单只认 empty() 声明过的 key，
   * 漏了它（原来就没有）会导致 `form.own` 永远是 undefined → 权限树一个节点都不勾。
   */
  own: string[]
}>({
  empty: () => ({
    id: 0,
    name: '',
    code: '',
    parent_id: 0,
    // 默认「仅本人」：档位不继承父角色、按「取最宽松」生效，漏配必须兜底到最窄范围
    data_scope: 4,
    data_scope_map: null,
    is_readonly: 0,
    status: 1,
    nodes: [],
    own: [],
  }),
  formRef,
  /*
   * 接口里的 bigint 列（id / parent_id / data_scope / status）经 PDO 回来可能是字符串：
   * 不归一化的话 el-select 的 `:value="0"`（number）匹配不上 `"0"`，
   * 父角色下拉就会原样显示一个「0」而不是「无（顶级）」。
   */
  read: (id) =>
    roleRead(Number(id)).then((raw) => {
      const data = raw as Record<string, unknown>
      return {
        ...data,
        id: Number(data.id ?? 0),
        parent_id: Number(data.parent_id ?? 0),
        data_scope: Number(data.data_scope ?? 4),
        is_readonly: Number(data.is_readonly ?? 0),
        status: Number(data.status ?? 0),
      } as Partial<{ id: number; name: string; code: string; is_readonly: number; own: string[] }>
    }),
  afterOpen: async (isEdit) => {
    // 按模块档位：对象 → 行（空对象与 null 等价，都是「不覆盖」）
    scopeMapRows.value = Object.entries(form.data_scope_map ?? {}).map(([module, scope]) => ({
      module,
      scope: Number(scope) || 1,
    }))
    await nextTick()
    // own 必须在 empty() 里声明过才会被回填（见上方注释）
    treeRef.value?.setCheckedKeys(isEdit ? form.own : [])
    // 模块面板读的是自己存的勾选快照，回填后必须同步一次
    syncChecked()
    // 回填完才是「未修改」的基线，早一步会把自动回填算成用户改动
    takeSnapshot()
  },
  submit: async (data) => {
    // 行 → 对象：键去空白，空键丢弃；一行为空等价于「不覆盖」
    const scopeMap: Record<string, number> = {}
    for (const row of scopeMapRows.value) {
      const key = row.module.trim()
      if (key !== '') {
        scopeMap[key] = row.scope
      }
    }

    // 显式构造提交体：不要把 roleRead() 回显的 own / inherited 这类只读字段带回去
    const payload = {
      id: data.id,
      name: data.name,
      code: data.code,
      parent_id: data.parent_id,
      data_scope: data.data_scope,
      // 空对象 = 清空覆盖（后端按 null 处理）；非空由后端做严格校验
      data_scope_map: Object.keys(scopeMap).length > 0 ? JSON.stringify(scopeMap) : null,
      is_readonly: data.is_readonly,
      status: data.status,
      nodes: (treeRef.value?.getCheckedKeys() ?? []) as string[],
    }
    return payload.id ? roleUpdate(payload) : roleSave(payload)
  },
  /**
   * 保存成功但体检报了问题：不关抽屉，就地展示，让人看着改。
   *
   * 新建时还要把返回的 id 回填进表单 —— 否则再点一次「确定」会再建一个角色
   * （表单里的 id 还是 0，走的就是新增接口）。
   */
  keepOpenAfterSubmit: (result) => {
    const data = result as { id?: number; warnings?: string[] } | null
    const warnings = data?.warnings ?? []

    if (data?.id) {
      form.id = data.id
    }
    healthWarnings.value = warnings

    return warnings.length > 0
  },
  successMessage: () => t('cccms.role.saveSuccess'),
  onSuccess: async () => {
    // 保存成功后刷新基线，否则「保存完再关窗」会被当成有未保存的修改
    await nextTick()
    takeSnapshot()
    load()
    await loadOptions()
  },
})

/* ---- 新建：照现有角色抄 ---- */
/**
 * 选中源角色后：勾上它**自身**的节点，并把名称 / 标识 / 档位补一份。
 *
 * 只取 `own` 不取 `inherited` —— 继承来的节点由父角色提供，这里再勾一遍
 * 会在授权表里留下大量冗余直连，日后父角色调整时看不出「哪些是本角色自己要的」。
 * 口径与后端「复制角色」接口一致。
 */
async function applyCopySource(value: number | '' | undefined): Promise<void> {
  const sourceId = Number(value ?? 0)
  if (!sourceId) {
    copyFromId.value = ''
    return
  }

  const data = await roleRead(sourceId)
  form.name = t('cccms.role.copyNameSuffix', { name: String(data.name ?? '') })
  form.code = `${String(data.code ?? '')}_copy`
  form.parent_id = Number(data.parent_id ?? 0)
  form.data_scope = Number(data.data_scope ?? 4)
  form.is_readonly = Number(data.is_readonly ?? 0)
  // 副本一律启用：源角色可能是「另存为模板」留下的禁用角色，
  // 把禁用状态带过来会让人以为新建后不生效。
  form.status = 1

  const scopeMap = data.data_scope_map as Record<string, number> | null | undefined
  scopeMapRows.value = Object.entries(scopeMap ?? {}).map(([module, scope]) => ({
    module,
    scope: Number(scope) || 1,
  }))

  await nextTick()
  treeRef.value?.setCheckedKeys((data.own ?? []) as string[])
  syncChecked()
  // 这里**不**刷新基线：抄完源角色就是一次实质改动，
  // 直接关掉等于白抄一趟，应该按「有未保存修改」提醒。
}

/** 新增时默认挂在左侧选中的角色下 */
function openCreate(): void {
  copyFromId.value = ''
  healthWarnings.value = []
  openRoleCreate({ parent_id: currentId.value })
}

function openEdit(record: Row): void {
  copyFromId.value = ''
  healthWarnings.value = []
  void openRoleEdit(record.id)
}

/* ---- 关闭确认：勾了半天的权限树不能被一个 ESC 清掉 ---- */
/**
 * 表单「脏值指纹」：只取会写进后端的字段 + 已勾选节点。
 * 节点排序后再比，所以「勾上又取消」不算修改。
 */
function formSignature(): string {
  return JSON.stringify({
    name: form.name,
    code: form.code,
    parent_id: form.parent_id,
    data_scope: form.data_scope,
    is_readonly: form.is_readonly,
    status: form.status,
    scopeMap: scopeMapRows.value
      .map((row) => ({ module: row.module.trim(), scope: row.scope }))
      .filter((row) => row.module !== ''),
    nodes: [...((treeRef.value?.getCheckedKeys() ?? []) as string[])].sort(),
  })
}

/** 打开抽屉时的基线；空串表示基线还没建立（此时不拦关闭） */
const formBaseline = ref('')

function takeSnapshot(): void {
  formBaseline.value = formSignature()
}

/**
 * 关闭前确认。
 *
 * `before-close` 只在用户动作（X / ESC）时触发；保存成功后是 `visible = false` 直接关，
 * 不会走到这里，所以不需要额外记「刚保存过」。遮罩点击已在模板里关掉。
 */
async function handleFormClose(done: () => void): Promise<void> {
  if (saving.value || formBaseline.value === '' || formSignature() === formBaseline.value) {
    done()
    return
  }

  try {
    await ElMessageBox.confirm(t('cccms.role.discardConfirm'), t('core.common.tip'), { type: 'warning' })
    done()
  } catch {
    // 用户点了取消：保持抽屉打开
  }
}

/**
 * el-tree 的 default-expand-all 只在初始化时生效，
 * 所以通过 key 重挂载来切换，重挂载前先记住已勾选节点。
 */
function toggleExpandAll(): void {
  const checked = (treeRef.value?.getCheckedKeys() ?? []) as string[]
  expandAll.value = !expandAll.value
  treeKey.value += 1
  nextTick(() => {
    treeRef.value?.setCheckedKeys(checked)
    syncChecked()
  })
}

/**
 * 语言切换后刷新**权限树**的节点标题（菜单名 / 按钮名）。
 *
 * 这些标题是后端按 `Accept-Language` 下发的（`MenuLogic::localizeTitles()`），
 * 前端 i18n 变了它们不会变。el-tree 的节点标题不是响应式的，只能重挂载 ——
 * 做法与 `toggleExpandAll()` 完全一致：先记住已勾选节点，重挂后再恢复，
 * 避免用户勾了一半的授权被切语言清空。
 */
async function relocalizeMenuTree(): Promise<void> {
  try {
    const checked = (treeRef.value?.getCheckedKeys() ?? []) as string[]
    menuTreeData.value = await menuTree()
    treeKey.value += 1
    await nextTick()
    treeRef.value?.setCheckedKeys(checked)
    syncChecked()
  } catch {
    // 切语言的附带刷新失败不该打断页面
  }
}

watch(currentLocale, () => {
  void relocalizeMenuTree()
})

function checkAllNodes(): void {
  treeRef.value?.setCheckedKeys(collectNodeKeys(menuTreeData.value))
  syncChecked()
}

function clearAllNodes(): void {
  treeRef.value?.setCheckedKeys([])
  syncChecked()
}

function collectNodeKeys(nodes: MenuNode[]): string[] {
  const out: string[] = []
  const walk = (items: MenuNode[]) => {
    for (const item of items) {
      if (item.node) {
        out.push(String(item.node))
      }
      const children = item.children
      if (children?.length) {
        walk(children)
      }
    }
  }
  walk(nodes)
  return out
}

async function onDelete(id: number): Promise<void> {
  await roleDelete(id)
  ElMessage.success(t('cccms.role.deleteSuccess'))
  load()
  await loadOptions()
}

/* ---- 成员 ---- */
const memberOpen = ref(false)
const memberTarget = ref<Row | null>(null)
const memberTitle = computed(() =>
  memberTarget.value ? t('cccms.role.memberTitle', { name: memberTarget.value.name ?? '' }) : '',
)

function openMembers(row: Row): void {
  memberTarget.value = row
  memberOpen.value = true
}

/* ---- 授权变更流水（只读，数据在抽屉内部自己拉） ---- */
const grantLogOpen = ref(false)
const grantLogTarget = ref<Row | null>(null)

function openGrantLogs(row: Row): void {
  grantLogTarget.value = row
  grantLogOpen.value = true
}

/* ---- 权限对比（只读；角色列表复用 parentOptions） ---- */
const compareOpen = ref(false)

/* ---- 业务资源授权 ---- */
const resourceVisible = ref(false)
const resourceSaving = ref(false)
const resourceTarget = ref<Row | null>(null)
const resourceTypes = ref<ResourceType[]>([])
// 不再硬编码任何业务类型：初值由后端类型字典的第一项决定（类型来自插件登记）
const resourceType = ref('')
const resourceIdsText = ref('')
/** 当前类型是否提供候选（插件登记了 options provider） */
const resourceRemote = ref(false)
const resourceOptions = ref<ResourceOption[]>([])
const resourceIds = ref<string[]>([])
const resourceLoading = ref(false)

async function openResource(row: Row): Promise<void> {
  resourceTarget.value = row
  resourceType.value = ''
  resourceIdsText.value = ''
  resourceIds.value = []
  resourceOptions.value = []
  resourceRemote.value = false
  resourceVisible.value = true
  // 空 type = 只取类型字典；后端一把类型都没登记时字典为空，弹窗里提示即可
  const first = await roleResourceIndex({ id: row.id, resource_type: '' })
  resourceTypes.value = first.types ?? []
  resourceType.value = resourceTypes.value[0]?.value ?? ''
  if (resourceType.value) {
    await loadResource()
  }
}

async function loadResource(): Promise<void> {
  if (!resourceTarget.value || !resourceType.value) return
  const res = await roleResourceIndex({ id: resourceTarget.value.id, resource_type: resourceType.value })
  if (res.types?.length) resourceTypes.value = res.types
  resourceRemote.value =
    res.remote === true || resourceTypes.value.find((o) => o.value === resourceType.value)?.remote === true
  resourceIds.value = res.ids ?? []
  resourceIdsText.value = (res.ids ?? []).join('\n')
  mergeOptions(res.options ?? [])
}

/** 远程搜索候选（同一个接口：keyword 只影响候选，不影响已保存的授权） */
async function searchResource(keyword: string): Promise<void> {
  if (!resourceTarget.value || !resourceType.value || !resourceRemote.value) return
  resourceLoading.value = true
  try {
    const res = await roleResourceIndex({
      id: resourceTarget.value.id,
      resource_type: resourceType.value,
      keyword,
    })
    mergeOptions(res.options ?? [])
  } finally {
    resourceLoading.value = false
  }
}

/** 已选中的项必须并进选项，否则 el-select 只显示裸 ID */
function mergeOptions(options: ResourceOption[]): void {
  const merged = new Map<string, string>()
  for (const o of options) merged.set(o.value, o.label)
  for (const id of resourceIds.value) {
    if (!merged.has(id)) merged.set(id, id)
  }
  resourceOptions.value = [...merged].map(([value, label]) => ({ value, label }))
}

async function saveResource(): Promise<void> {
  if (!resourceTarget.value) return
  const ids = resourceRemote.value
    ? [...resourceIds.value]
    : resourceIdsText.value
        .split(/[\s,，;；]+/)
        .map((s) => s.trim())
        .filter(Boolean)
  resourceSaving.value = true
  try {
    await roleResourceSave({ id: resourceTarget.value.id, resource_type: resourceType.value, ids })
    ElMessage.success(t('cccms.role.resourceSaveSuccess'))
    resourceVisible.value = false
  } finally {
    resourceSaving.value = false
  }
}

onMounted(loadOptions)
</script>

<style scoped>
/*
 * 抽屉主体：滚动交给 el-drawer 的 body（撑满视口高度），
 * 这里只留右侧一点空隙，避免滚动条紧贴内容。
 */
.drawer-body {
  padding-right: 6px;
}

/* 授权体检提示：贴在表单顶部；关掉后不再占位 */
.health-alert {
  margin-bottom: 12px;
}

.health-list {
  margin: 4px 0 0;
  padding-left: 18px;
  line-height: 1.7;
}

/* 底部操作区：固定在 footer 槽里，表单主体滚动时始终可见 */
.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.form-tip {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
}

.form-tip-inline {
  margin: 0 0 0 10px;
}

/* 按模块档位：一行 = 模块键 + 档位 */
.scope-map {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;
}

.scope-map-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.scope-map-key {
  flex: 1;
}

.scope-map-value {
  width: 180px;
}

.node-panel {
  width: 100%;
  overflow: hidden;
  border: 1px solid var(--art-card-border);
  border-radius: calc(var(--art-radius) - 2px);
}

/* 按模块定档：贴住面板顶部，与下面的按钮树用一条分隔线分开 */
.tier-panel {
  padding: 10px 12px;
  background: var(--art-body-bg);
  border-bottom: 1px solid var(--art-card-border);
}

.tier-head {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 12px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.tier-head-text {
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  gap: 4px 8px;
  align-items: baseline;
  min-width: 0;
}

.tier-title {
  font-size: 13px;
  font-weight: 600;
}

.tier-tip {
  font-size: 12px;
  color: var(--art-muted);
}

.tier-filter {
  flex: none;
  width: 170px;
}

/*
 * 表格式排版：模块名（可伸缩）/ 档位（定宽）/ 清空（定宽），
 * 表头随列表滚动吸顶，几十个模块看下来列不会错位。
 */
.tier-list {
  max-height: 216px;
  overflow-y: auto;
  scrollbar-gutter: stable;
}

.tier-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 172px 48px;
  grid-template-areas: 'name level clear';
  gap: 8px;
  align-items: center;
  padding: 3px 4px;
  border-radius: 4px;
}

.tier-row:not(.tier-row-head):hover {
  background: var(--art-hover-bg);
}

.tier-row-head {
  position: sticky;
  top: 0;
  z-index: 1;
  padding-bottom: 5px;
  font-size: 12px;
  color: var(--art-muted);
  background: var(--art-body-bg);
  border-bottom: 1px solid var(--art-card-border);
  border-radius: 0;
}

.tier-row-level {
  grid-area: level;
  text-align: center;
}

.tier-cell-name {
  display: flex;
  grid-area: name;
  gap: 6px;
  align-items: center;
  min-width: 0;
}

.tier-name {
  overflow: hidden;
  font-size: 13px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.tier-cell-name :deep(.el-tag) {
  flex: none;
}

/* 三档按钮等分列宽：一行行看下来选中态的位置是固定的 */
.tier-level {
  display: flex;
  grid-area: level;
  width: 172px;
}

.tier-level :deep(.el-radio-button) {
  flex: 1;
}

.tier-level :deep(.el-radio-button__inner) {
  width: 100%;
  padding: 5px 0;
}

.tier-clear {
  grid-area: clear;
  justify-self: end;
  padding: 0;
}

.tier-empty {
  padding: 14px 4px;
  font-size: 12px;
  color: var(--art-muted);
  text-align: center;
}

/* 按钮级微调：工具条跟在标题后面，和上面的档位面板分开 */
.node-tree-head {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 10px;
  align-items: center;
  justify-content: space-between;
  padding: 8px 10px;
  border-bottom: 1px solid var(--art-card-border);
}

.node-tree-title {
  font-size: 13px;
  font-weight: 600;
}

.node-tree-tools {
  display: flex;
  flex-wrap: wrap;
  gap: 2px;
}

/*
 * 权限树高度：原来在弹窗里只给 240px（弹窗本身限高 66vh，树再高整窗就超出去了），
 * 勾选时几乎全程在滚。改成抽屉后高度由视口决定，这里给到 42vh，
 * 常见笔记本（1080p）一屏能看到 20 行左右。
 */
.node-tree {
  max-height: 42vh;
  padding: 8px 6px;
  overflow-y: auto;
}

/*
 * 手机上抽屉只有一屏宽，三列并排会把模块名挤成一条线：
 * 档位换到第二行整行铺开，表头直接隐藏。
 */
@media (max-width: 768px) {
  .tier-row {
    grid-template-columns: minmax(0, 1fr) 48px;
    grid-template-areas:
      'name clear'
      'level level';
    row-gap: 6px;
  }

  .tier-row-head {
    display: none;
  }

  .tier-level {
    width: 100%;
  }

  .tier-filter {
    width: 100%;
  }
}

/* 节点标题 + 高危提示图标：图标不能挤动勾选框的点击区 */
.node-label {
  display: inline-flex;
  gap: 4px;
  align-items: center;
}

.node-hint {
  color: var(--art-warning, #e6a23c);
  cursor: help;
}
</style>
