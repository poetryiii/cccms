<!--
  角色权限对比（只读）。

  排查「为什么他能进这个页面、我不能」时，逐个展开两棵授权树太慢，
  这里直接给出三组结论：仅基准有 / 仅对照有 / 共同拥有，外加数据范围差异。

  比的是**有效权限**（自身 + 继承）：口径与实际鉴权一致。只看自身节点会把
  「子角色靠父角色拿到的菜单」报成差异，反而误导排查。
-->
<template>
  <el-dialog
    :model-value="open"
    :title="t('cccms.role.compareTitle')"
    width="760px"
    top="8vh"
    :close-on-click-modal="false"
    destroy-on-close
    @update:model-value="(value: boolean) => emit('update:open', value)"
  >
    <div class="cmp-selects">
      <el-select v-model="leftId" :placeholder="t('cccms.role.compareLeft')" class="cmp-select" @change="load">
        <el-option
          v-for="role in roles"
          :key="role.id"
          :label="role.name ?? ''"
          :value="role.id"
          :disabled="role.id === rightId"
        />
      </el-select>
      <span class="cmp-vs">vs</span>
      <el-select v-model="rightId" :placeholder="t('cccms.role.compareRight')" class="cmp-select" @change="load">
        <el-option
          v-for="role in roles"
          :key="role.id"
          :label="role.name ?? ''"
          :value="role.id"
          :disabled="role.id === leftId"
        />
      </el-select>
    </div>

    <div v-loading="loading" class="cmp-body">
      <template v-if="result">
        <div class="cmp-summary">
          <el-tag type="info" effect="plain">{{
            t('cccms.role.compareCommon', { count: result.nodes.common })
          }}</el-tag>
          <el-tag type="warning" effect="plain">
            {{ t('cccms.role.compareOnlyLeft', { name: result.left.name }) }}：{{ result.nodes.only_left.length }}
          </el-tag>
          <el-tag type="success" effect="plain">
            {{ t('cccms.role.compareOnlyRight', { name: result.right.name }) }}：{{ result.nodes.only_right.length }}
          </el-tag>
        </div>

        <div class="cmp-scope">
          <div class="cmp-section-title">{{ t('cccms.role.compareScope') }}</div>
          <div class="cmp-scope-row">
            <span class="cmp-scope-key">{{ t('cccms.role.dataScope') }}</span>
            <span :class="['cmp-scope-value', { 'cmp-diff': result.scope.left !== result.scope.right }]">
              {{ scopeText(result.scope.left) }} → {{ scopeText(result.scope.right) }}
            </span>
          </div>
          <div v-for="row in result.scope.map" :key="row.key" class="cmp-scope-row">
            <span class="cmp-scope-key">{{ row.key }}</span>
            <span class="cmp-scope-value cmp-diff"> {{ scopeText(row.left) }} → {{ scopeText(row.right) }} </span>
          </div>
          <div v-if="!hasScopeDiff" class="cmp-muted">{{ t('cccms.role.compareNoScopeDiff') }}</div>
        </div>

        <div v-if="isSame" class="cmp-same">
          <el-empty :description="t('cccms.role.compareSame')" :image-size="60" />
        </div>
        <div v-else class="cmp-columns">
          <div class="cmp-column">
            <div class="cmp-section-title">
              {{ t('cccms.role.compareOnlyLeft', { name: result.left.name }) }}
            </div>
            <div class="cmp-list">
              <div v-for="node in result.nodes.only_left" :key="node.node" class="cmp-item">
                <span class="cmp-item-title">{{ node.title }}</span>
                <span class="cmp-muted">{{ node.node }}</span>
              </div>
              <el-empty
                v-if="!result.nodes.only_left.length"
                :description="t('cccms.role.compareNone')"
                :image-size="50"
              />
            </div>
          </div>
          <div class="cmp-column">
            <div class="cmp-section-title">
              {{ t('cccms.role.compareOnlyRight', { name: result.right.name }) }}
            </div>
            <div class="cmp-list">
              <div v-for="node in result.nodes.only_right" :key="node.node" class="cmp-item">
                <span class="cmp-item-title">{{ node.title }}</span>
                <span class="cmp-muted">{{ node.node }}</span>
              </div>
              <el-empty
                v-if="!result.nodes.only_right.length"
                :description="t('cccms.role.compareNone')"
                :image-size="50"
              />
            </div>
          </div>
        </div>
      </template>

      <el-empty v-else-if="!loading" :description="t('cccms.role.compareEmpty')" :image-size="70" />
    </div>
  </el-dialog>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:role:compare-dialog' })

import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { roleCompare, type RoleCompareResult } from '@/api/role'

const props = defineProps<{
  open: boolean
  /** 可选的平台内角色（角色页已有一份扁平列表，传下来避免再查一次） */
  roles: { id: number; name?: string }[]
}>()

const emit = defineEmits<{ 'update:open': [boolean] }>()

const { t } = useI18n({ useScope: 'global' })

const leftId = ref<number | undefined>(undefined)
const rightId = ref<number | undefined>(undefined)
const loading = ref(false)
const result = ref<RoleCompareResult | null>(null)

const isSame = computed(() => {
  const data = result.value

  return data !== null && data.nodes.only_left.length === 0 && data.nodes.only_right.length === 0 && !hasScopeDiff.value
})

const hasScopeDiff = computed(() => {
  const data = result.value

  return data !== null && (data.scope.left !== data.scope.right || data.scope.map.length > 0)
})

const scopeMap = computed<Record<number, string>>(() => ({
  1: t('cccms.role.scopeAll'),
  2: t('cccms.role.scopeDeptAndBelow'),
  3: t('cccms.role.scopeDept'),
  4: t('cccms.role.scopeSelf'),
  5: t('cccms.role.scopeCustomShort'),
}))

/** 档位文案；null = 该模块没有覆盖（走基础档位） */
function scopeText(scope: number | null): string {
  if (scope === null) {
    return t('cccms.role.compareNoValue')
  }

  return scopeMap.value[scope] ?? String(scope)
}

async function load(): Promise<void> {
  if (!leftId.value || !rightId.value || leftId.value === rightId.value) {
    result.value = null
    return
  }

  loading.value = true
  try {
    result.value = await roleCompare({ left: leftId.value, right: rightId.value })
  } finally {
    loading.value = false
  }
}

// 每次打开都清空上次的选择：不同角色对之间的差异没有可比性，留着反而误读
watch(
  () => props.open,
  (open) => {
    if (open) {
      leftId.value = undefined
      rightId.value = undefined
      result.value = null
    }
  },
)
</script>

<style scoped>
.cmp-selects {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.cmp-select {
  flex: 1;
  min-width: 200px;
}

.cmp-vs {
  font-size: 12px;
  color: var(--art-text-gray-500);
}

.cmp-body {
  min-height: 180px;
  margin-top: 16px;
}

.cmp-summary {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}

.cmp-section-title {
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 600;
}

.cmp-scope {
  padding: 8px 12px;
  margin-bottom: 12px;
  background: var(--art-main-bg-color);
  border-radius: calc(var(--custom-radius) / 2 + 2px);
}

.cmp-scope-row {
  display: flex;
  gap: 8px;
  align-items: baseline;
  padding: 3px 0;
  font-size: 13px;
}

.cmp-scope-key {
  min-width: 180px;
  color: var(--art-text-gray-500);
}

.cmp-scope-value {
  font-weight: 600;
}

/* 差异行高亮：扫一眼就知道哪几项不一样 */
.cmp-diff {
  color: var(--art-warning, #e6a23c);
}

.cmp-columns {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

/* 窄屏两列会挤成一条，直接堆叠 */
@media (max-width: 640px) {
  .cmp-columns {
    grid-template-columns: 1fr;
  }
}

.cmp-list {
  max-height: 42vh;
  padding: 6px 10px;
  overflow-y: auto;
  border: 1px solid var(--art-card-border);
  border-radius: calc(var(--art-radius) - 2px);
}

.cmp-item {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: baseline;
  padding: 4px 0;
  font-size: 13px;
}

.cmp-item + .cmp-item {
  border-top: 1px dashed var(--art-card-border);
}

.cmp-item-title {
  font-weight: 600;
}

.cmp-muted {
  font-size: 12px;
  color: var(--art-text-gray-500);
}

.cmp-same {
  padding-top: 8px;
}
</style>
