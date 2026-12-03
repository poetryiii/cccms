<template>
  <el-dialog
    :model-value="modelValue"
    :title="title || t('cccms.changeLog.title')"
    width="680px"
    append-to-body
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
    @open="load"
  >
    <div v-loading="loading" class="art-change">
      <el-empty v-if="!loading && items.length === 0" :description="t('cccms.changeLog.empty')" />

      <el-timeline v-else>
        <el-timeline-item
          v-for="item in items"
          :key="item.id"
          :timestamp="item.create_time"
          placement="top"
          :type="ITEM_TYPE[item.action]"
        >
          <div class="art-change__head">
            <el-tag :type="ITEM_TYPE[item.action]" size="small" effect="plain">{{ actionLabel(item.action) }}</el-tag>
            <span class="art-change__who">{{ item.operator_name || t('cccms.changeLog.system') }}</span>
            <span v-if="item.reason" class="art-change__reason">{{ t('cccms.changeLog.reason') }}：{{ item.reason }}</span>
          </div>

          <!-- 每个字段一行差异：比「整行快照」好读，日志里也不会有半屏没变的字段 -->
          <el-table v-if="item.fields.length > 0" :data="item.fields" size="small" border class="art-change__fields">
            <el-table-column prop="field" :label="t('cccms.changeLog.field')" width="130" />
            <el-table-column :label="t('cccms.changeLog.before')" min-width="150">
              <template #default="{ row }">
                <span :class="{ 'art-change__nil': row.before === null }">{{ render(row.before) }}</span>
              </template>
            </el-table-column>
            <el-table-column :label="t('cccms.changeLog.after')" min-width="150">
              <template #default="{ row }">
                <span :class="{ 'art-change__nil': row.after === null }">{{ render(row.after) }}</span>
              </template>
            </el-table-column>
          </el-table>
        </el-timeline-item>
      </el-timeline>
    </div>
  </el-dialog>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage } from 'element-plus'
import { getChangeTimeline, type ChangeAction, type ChangeItem } from '@/api/change-log'

/**
 * 变更时间线（改前 / 改后）。
 *
 * 两处刻意设计：
 *   1. **按需拉取**：只在 `@open` 时请求，不做 `watch` —— 详情页/抽屉里这个入口是
 *      「偶尔点一下」，提前拉等于给每次打开列表都加一次查询。
 *   2. **差异按字段平铺**：后端只存变化字段，前端不再做「整行快照对比」，
 *      避免两个组件各算一遍、还算得不一样。
 */
const props = withDefaults(
  defineProps<{
    modelValue: boolean
    /** 资源类型，如 `cccms:dict_item` */
    resource: string
    /** 资源 ID */
    id: number
    title?: string
  }>(),
  { title: '' },
)

const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()

const { t } = useI18n({ useScope: 'global' })

const ITEM_TYPE: Record<ChangeAction, 'success' | 'primary' | 'danger'> = {
  create: 'success',
  update: 'primary',
  delete: 'danger',
}

const loading = ref(false)
const items = ref<ChangeItem[]>([])

function actionLabel(action: ChangeAction): string {
  return t(`cccms.changeLog.action_${action}`)
}

async function load(): Promise<void> {
  if (!props.resource || props.id <= 0) {
    items.value = []

    return
  }

  loading.value = true
  try {
    items.value = await getChangeTimeline(props.resource, props.id)
  } catch {
    items.value = []
    ElMessage.error(t('cccms.changeLog.loadFailed'))
  } finally {
    loading.value = false
  }
}

/** 空值给「—」而不是空白：空白分不清「改成了空字符串」还是「这一侧本来没有」 */
function render(value: unknown): string {
  if (value === null || value === undefined || value === '') {
    return '—'
  }

  return typeof value === 'string' ? value : JSON.stringify(value)
}
</script>

<style scoped>
.art-change {
  max-height: 60vh;
  overflow-y: auto;
  padding-right: 4px;
}

.art-change__head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 6px;
}

.art-change__who {
  font-size: 13px;
  color: var(--art-main);
}

.art-change__reason {
  font-size: 12px;
  color: var(--art-sub);
}

.art-change__fields {
  margin-top: 4px;
}

.art-change__nil {
  color: var(--art-sub);
}
</style>
