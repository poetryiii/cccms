<!--
  角色 / 部门「成员」抽屉（两处共用，行为完全对称，只有接口不同）。

  为什么用原生 `el-table` 而不是 `ArtTable`：`ArtTable` 的筛选记忆 / 列设置都按**路由**存
  localStorage，抽屉和宿主页面在同一条路由上，接进去会互相覆盖对方的筛选条件与列序。
  这里只有「一个关键字 + 分页」，不值得为它再引一套按表区分的存储键。

  为什么增删是独立接口而不是复用用户页的「批量分配」：批量分配是**整体替换**，
  从角色页拿它加人会把这个人原有的其它角色清空。后端 `MemberLogic` 是增量语义。
-->
<template>
  <el-drawer
    :model-value="open"
    :title="title"
    :size="panelSize"
    :direction="drawerDirection"
    destroy-on-close
    @update:model-value="(value: boolean) => emit('update:open', value)"
  >
    <div class="art-member">
      <div class="art-member-toolbar">
        <el-input
          v-model="keyword"
          clearable
          :placeholder="t('core.common.member.keywordPlaceholder')"
          class="art-member-keyword"
          @keyup.enter="reload"
          @clear="reload"
        />
        <el-button @click="reload">
          <template #icon><i class="ri-search-line" /></template>
          {{ t('core.common.search') }}
        </el-button>
        <el-button v-auth="addAuth" type="primary" @click="pickerOpen = true">
          <template #icon><i class="ri-user-add-line" /></template>
          {{ t('core.common.member.add') }}
        </el-button>
      </div>
      <div class="art-member-tip">{{ t('core.common.member.tip') }}</div>

      <el-table v-loading="loading" :data="rows" :empty-text="t('core.common.member.empty')" size="small">
        <el-table-column prop="username" :label="t('core.common.member.username')" min-width="140" />
        <el-table-column prop="nickname" :label="t('core.common.member.nickname')" min-width="140" />
        <el-table-column :label="t('core.common.member.status')" width="90" align="center">
          <template #default="{ row }">
            <ArtStatusTag :value="row.status" :map="statusMap" />
          </template>
        </el-table-column>
        <el-table-column :label="t('core.table.action')" width="90" align="center">
          <template #default="{ row }">
            <el-popconfirm
              :title="t('core.common.member.removeConfirm', { name: labelOf(row) })"
              @confirm="remove(row)"
            >
              <template #reference>
                <el-button v-auth="removeAuth" link type="danger">{{ t('core.common.member.remove') }}</el-button>
              </template>
            </el-popconfirm>
          </template>
        </el-table-column>
      </el-table>

      <el-pagination
        v-model:current-page="page"
        v-model:page-size="limit"
        class="art-member-pager"
        :total="total"
        :page-sizes="[10, 20, 50]"
        layout="total, sizes, prev, pager, next"
        size="small"
        background
        @current-change="load"
        @size-change="onSizeChange"
      />
    </div>

    <ArtUserPicker
      v-model:open="pickerOpen"
      v-model="picked"
      :title="t('core.common.member.pickTitle')"
      :search-placeholder="t('core.common.member.pickPlaceholder')"
      :search="searchCandidates"
      :resolve-names="resolveNames"
      :label-fn="labelOf"
      label-key="username"
      @change="onPicked"
    />
  </el-drawer>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import ArtStatusTag, { type StatusMeta } from './ArtStatusTag.vue'
import ArtUserPicker, { type ArtUserPickerName } from './ArtUserPicker.vue'
import type { BatchResult } from '@/api/user'
import type { MemberUserRow, PageResult } from '@/api/types'
import { useBreakpoint } from '@/composables/useBreakpoint'

defineOptions({ name: 'ArtMemberDrawer' })

const { t } = useI18n({ useScope: 'global' })

/**
 * 47vw 在 375px 屏上只有 176px，而抽屉内的搜索框最小宽度就是 180px ——
 * 一打开就横向滚动。窄屏统一铺满 + 底部弹出（见 useBreakpoint）。
 */
const { drawerSize, drawerDirection } = useBreakpoint()
const panelSize = drawerSize('47vw')

const props = withDefaults(
  defineProps<{
    /** 受控显隐（`v-model:open`） */
    open: boolean
    /** 目标 id：角色 id 或部门 id */
    targetId: number
    /** 抽屉标题（带目标名称） */
    title: string
    /** 成员分页 */
    listApi: (params: Record<string, unknown>) => Promise<PageResult<MemberUserRow>>
    /** 候选成员搜索（后端已排除已在目标下的人） */
    candidatesApi: (params: { id: number; keyword?: string; ids?: number[] }) => Promise<MemberUserRow[]>
    /** 加入成员（增量） */
    addApi: (data: { id: number; ids: number[] }) => Promise<BatchResult>
    /** 移出成员（增量） */
    removeApi: (data: { id: number; ids: number[] }) => Promise<BatchResult>
    /**
     * 添加成员 / 移出成员的权限点（两个是**独立接口**，权限也各自独立，缺省不校验）。
     * 别把两者合成一个数组传 —— 「能加」不等于「能移」。
     */
    addAuth?: string
    removeAuth?: string
  }>(),
  { addAuth: undefined, removeAuth: undefined },
)

const emit = defineEmits<{ 'update:open': [value: boolean] }>()

const statusMap = computed<Record<string, StatusMeta>>(() => ({
  '1': ['success', t('core.common.member.enabled')],
  '0': ['info', t('core.common.member.disabled')],
}))

const rows = ref<MemberUserRow[]>([])
const total = ref(0)
const page = ref(1)
const limit = ref(10)
const loading = ref(false)
const keyword = ref('')

/** 展示文本：`username（昵称）`，昵称为空时只显示用户名 */
function labelOf(row: Record<string, any>): string {
  const name = String(row.username ?? '')
  const nick = String(row.nickname ?? '')
  return nick ? `${name}（${nick}）` : name
}

function onSizeChange(): void {
  page.value = 1
  void load()
}

async function load(): Promise<void> {
  if (!props.targetId) {
    rows.value = []
    total.value = 0
    return
  }
  loading.value = true
  try {
    const result = await props.listApi({
      id: props.targetId,
      keyword: keyword.value.trim(),
      page: page.value,
      limit: limit.value,
    })
    rows.value = result.list ?? []
    total.value = result.total ?? 0
  } finally {
    loading.value = false
  }
}

/** 重新查询：换关键字 / 加人之后都要回到第 1 页，否则会停在一个不存在的页码上 */
function reload(): void {
  page.value = 1
  void load()
}

// 打开抽屉或切换目标（角色 / 部门）时重新查询
watch(
  () => [props.open, props.targetId] as const,
  ([open]) => {
    if (open) {
      keyword.value = ''
      reload()
    }
  },
)

async function remove(row: MemberUserRow): Promise<void> {
  const result = await props.removeApi({ id: props.targetId, ids: [row.id] })
  ElMessage.success(t('core.common.member.removed', { count: result.affected }))
  reportSkipped(result)
  void load()
}

/* ---- 人员选择弹窗 ---- */

const pickerOpen = ref(false)
const picked = ref<number[]>([])
/** 搜索结果缓存：标签回显与展示文本都从这儿取，避免为了显示名字再打一次接口 */
const cache = ref<Record<number, MemberUserRow>>({})

function remember(list: MemberUserRow[]): void {
  const next = { ...cache.value }
  list.forEach((row) => {
    next[row.id] = row
  })
  cache.value = next
}

async function searchCandidates(kw: string): Promise<Record<string, any>[]> {
  const list = await props.candidatesApi({ id: props.targetId, keyword: kw })
  remember(list)
  return list
}

async function resolveNames(ids: number[]): Promise<ArtUserPickerName[]> {
  const missing = ids.filter((id) => !cache.value[id])
  if (missing.length) {
    remember(await props.candidatesApi({ id: props.targetId, ids: missing }))
  }
  return ids.map((id) => ({ id, name: cache.value[id] ? labelOf(cache.value[id]) : String(id) }))
}

/** 越权的 id 会被后端跳过，用提示说清楚，避免「加完人没变化」的困惑 */
function reportSkipped(result: BatchResult): void {
  if (result.skipped.length > 0) {
    ElMessage.warning(t('core.common.member.skipped', { count: result.skipped.length }))
  }
}

async function onPicked(people: ArtUserPickerName[]): Promise<void> {
  picked.value = []
  if (people.length === 0) {
    return
  }
  const result = await props.addApi({ id: props.targetId, ids: people.map((item) => item.id) })
  ElMessage.success(t('core.common.member.added', { count: result.affected }))
  reportSkipped(result)
  reload()
}
</script>

<style scoped>
.art-member {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.art-member-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.art-member-keyword {
  flex: 1;
  min-width: 180px;
}

.art-member-tip {
  margin: 8px 0;
  font-size: 12px;
  color: var(--art-muted);
}

.art-member-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
