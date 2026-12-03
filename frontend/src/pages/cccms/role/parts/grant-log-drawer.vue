<!--
  角色「授权变更流水」抽屉。

  回答的是合规与排障时最常问的一句话：**这个角色的权限是什么时候、被谁改的？**

  流水由后端按「每个节点一行」写入（`RoleGrantRecorder`），这里不再做二次聚合：
  平铺成时间轴，一行 = 一次可核对的变更，授予 / 收回 / 改档位各自一种动作标签。

  为什么不跟操作日志合并：`sys_log` 记的是「谁调了哪个接口」，
  改一次角色可能是「清空 + 重授 30 个节点」，日志里只有一行，
  看不出具体动了哪几个节点 —— 这正是流水要补的那一层。
-->
<template>
  <el-drawer
    :model-value="open"
    :title="t('cccms.role.grantLogTitle', { name: roleName })"
    :size="panelSize"
    :direction="drawerDirection"
    destroy-on-close
    @update:model-value="(value: boolean) => emit('update:open', value)"
  >
    <div v-loading="loading" class="grant-wrap">
      <div class="grant-toolbar">
        <el-select
          v-model="actions"
          class="grant-filter"
          multiple
          collapse-tags
          collapse-tags-tooltip
          clearable
          :placeholder="t('cccms.role.grantLogAction')"
          @change="reload"
        >
          <el-option v-for="option in actionOptions" :key="option.value" :label="option.label" :value="option.value" />
        </el-select>
      </div>
      <div class="grant-tip">{{ t('cccms.role.grantLogTip') }}</div>

      <el-timeline v-if="rows.length" class="grant-timeline">
        <el-timeline-item
          v-for="row in rows"
          :key="row.id"
          :timestamp="row.create_time"
          placement="top"
          :type="dotType(row.action)"
          :hollow="row.action === 'revoke'"
        >
          <div class="grant-head">
            <el-tag size="small" effect="plain" :type="tagType(row.action)">{{ actionText(row.action) }}</el-tag>
            <span class="grant-target">{{ targetText(row) }}</span>
            <!-- 节点标题是快照，slug 留着便于和接口报错 / 文档对上 -->
            <span v-if="showSlug(row)" class="grant-muted">{{ row.target }}</span>
          </div>

          <div class="grant-meta">
            <span class="grant-muted">
              {{ t('cccms.role.grantLogOperator') }}：{{ row.operator_name || row.operator_id || '—' }}
            </span>
            <span v-if="row.trace_id" class="grant-muted grant-trace" :title="row.trace_id">
              trace：{{ row.trace_id }}
            </span>
          </div>

          <div v-if="diffText(row)" class="grant-diff">{{ diffText(row) }}</div>
        </el-timeline-item>
      </el-timeline>

      <el-empty v-else-if="!loading" :description="t('cccms.role.grantLogEmpty')" :image-size="70" />

      <el-pagination
        v-if="total > limit"
        v-model:current-page="page"
        v-model:page-size="limit"
        class="grant-pager"
        :total="total"
        :page-sizes="[20, 50, 100]"
        layout="total, sizes, prev, pager, next"
        size="small"
        background
        @current-change="load"
        @size-change="onSizeChange"
      />
    </div>
  </el-drawer>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:role:grant-log-drawer' })

import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBreakpoint } from '@/composables/useBreakpoint'
import { roleGrantLogs, type RoleGrantLogRow } from '@/api/role'

const props = defineProps<{
  open: boolean
  roleId: number
  roleName: string
}>()

const emit = defineEmits<{ 'update:open': [boolean] }>()

const { t } = useI18n({ useScope: 'global' })

const { drawerSize, drawerDirection } = useBreakpoint()
const panelSize = drawerSize('720px')

const rows = ref<RoleGrantLogRow[]>([])
const total = ref(0)
const page = ref(1)
const limit = ref(20)
const loading = ref(false)
/** 多选的动作过滤，提交时拼成逗号串（与列表页其它筛选同一套写法） */
const actions = ref<string[]>([])

type TagType = 'primary' | 'success' | 'warning' | 'danger' | 'info'

/** 后端 `RoleGrantRecorder` 的 action 取值；文案与语言同步 */
const ACTION_LABELS: { value: string; key: string }[] = [
  { value: 'create', key: 'grantLogActionCreate' },
  { value: 'delete', key: 'grantLogActionDelete' },
  { value: 'grant', key: 'grantLogActionGrant' },
  { value: 'revoke', key: 'grantLogActionRevoke' },
  { value: 'change', key: 'grantLogActionChange' },
]

const actionOptions = computed(() =>
  ACTION_LABELS.map((item) => ({ value: item.value, label: t(`cccms.role.${item.key}`) })),
)

function actionText(action: string): string {
  const hit = ACTION_LABELS.find((item) => item.value === action)

  // 未登记的动作也要显示原文，而不是空白（后端将来加了新动作时不至于「看不见」）
  return hit ? t(`cccms.role.${hit.key}`) : action
}

function tagType(action: string): TagType {
  const map: Record<string, TagType> = {
    create: 'success',
    delete: 'danger',
    grant: 'primary',
    revoke: 'warning',
    change: 'info',
  }

  return map[action] ?? 'info'
}

/** 时间轴圆点：收回用空心 + 警告色，和「授予」在扫视时能一眼分开 */
function dotType(action: string): TagType {
  return action === 'revoke' ? 'warning' : tagType(action)
}

const scopeMap = computed<Record<number, string>>(() => ({
  1: t('cccms.role.scopeAll'),
  2: t('cccms.role.scopeDeptAndBelow'),
  3: t('cccms.role.scopeDept'),
  4: t('cccms.role.scopeSelf'),
  5: t('cccms.role.scopeCustomShort'),
}))

function scopeText(value: string): string {
  if (value === '') {
    return t('cccms.role.grantLogNoValue')
  }

  return scopeMap.value[Number(value)] ?? value
}

/**
 * 变更对象的人话标题。
 *
 * `target` 的形态由后端约定（见 `RoleGrantLogRow.target` 注释），
 * 这里只做展示映射，不猜业务名词。
 */
function targetText(row: RoleGrantLogRow): string {
  const target = row.target ?? ''

  if (target === '') {
    return t('cccms.role.grantLogSelf')
  }
  if (target === 'copy_from') {
    return t('cccms.role.grantLogCopyFrom', { name: row.target_title })
  }
  if (target === 'data_scope') {
    return t('cccms.role.dataScope')
  }
  if (target.startsWith('scope:')) {
    // 按模块档位：带上表名，否则「调整范围」这一行读不出改的是哪个模块
    return `${t('cccms.role.scopeMap')}：${target.slice('scope:'.length)}`
  }
  if (target.startsWith('resource:')) {
    const [, type, id] = target.split(':')
    return `${row.target_title || type}：${id}`
  }

  // 节点 slug：优先显示快照标题，取不到就显示 slug 本身
  return row.target_title || target
}

/** 节点行在标题之外再补一个 slug；档位 / 资源 / 来源角色行不需要 */
function showSlug(row: RoleGrantLogRow): boolean {
  const target = row.target ?? ''
  const isNode = target !== '' && !['copy_from', 'data_scope'].includes(target) && !/^(scope|resource):/.test(target)

  return isNode && row.target_title !== ''
}

/** 只有「改档位」有前后差异可读；授予 / 收回由动作标签本身表达 */
function diffText(row: RoleGrantLogRow): string {
  if (row.action !== 'change') {
    return ''
  }

  const before = row.before_value ?? ''
  const after = row.after_value ?? ''
  if (before === after) {
    return ''
  }

  const target = row.target ?? ''
  if (target === 'data_scope' || target.startsWith('scope:')) {
    return `${scopeText(before)} → ${scopeText(after)}`
  }

  return `${before || '—'} → ${after || '—'}`
}

function onSizeChange(): void {
  page.value = 1
  void load()
}

async function load(): Promise<void> {
  if (!props.roleId) {
    rows.value = []
    total.value = 0
    return
  }

  loading.value = true
  try {
    const result = await roleGrantLogs({
      id: props.roleId,
      action: actions.value.join(','),
      page: page.value,
      limit: limit.value,
    })
    rows.value = result.list ?? []
    total.value = result.total ?? 0
  } finally {
    loading.value = false
  }
}

/** 换筛选后回到第 1 页，否则会停在一个不存在的页码上 */
function reload(): void {
  page.value = 1
  void load()
}

// 打开抽屉或切换角色时重新查询；关掉不清数据，再打开会立刻被 loading 覆盖
watch(
  () => [props.open, props.roleId] as const,
  ([open]) => {
    if (open) {
      actions.value = []
      reload()
    }
  },
)
</script>

<style scoped>
.grant-wrap {
  /* 抽屉内容自己要能撑满，否则 loading 遮罩只盖住一小块 */
  min-height: 200px;
}

.grant-toolbar {
  display: flex;
  gap: 8px;
  align-items: center;
}

.grant-filter {
  flex: 1;
  max-width: 320px;
}

.grant-tip {
  margin: 8px 0 16px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--art-muted);
}

.grant-timeline {
  padding-left: 2px;
}

.grant-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  font-size: 13px;
}

.grant-target {
  font-weight: 600;
}

.grant-muted {
  font-size: 12px;
  color: var(--art-text-gray-500);
}

/* trace id 很长，限宽 + 省略，完整值放 title */
.grant-trace {
  max-width: 220px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.grant-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 4px;
}

.grant-diff {
  margin-top: 6px;
  padding: 4px 8px;
  font-size: 12px;
  color: var(--art-text-gray-600, var(--art-muted));
  background: var(--art-main-bg-color);
  border-radius: calc(var(--custom-radius) / 2);
}

.grant-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
