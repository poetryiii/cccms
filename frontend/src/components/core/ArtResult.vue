<template>
  <el-result :icon="icon" :title="title" :sub-title="description">
    <template #extra>
      <el-descriptions v-if="items.length" :column="1" size="small" border class="art-result-meta">
        <el-descriptions-item v-for="item in items" :key="item.label" :label="item.label">
          {{ item.value }}
        </el-descriptions-item>
      </el-descriptions>
      <div v-if="$slots.default" class="art-result-body"><slot /></div>
      <div class="art-result-actions">
        <slot name="actions" />
      </div>
    </template>
  </el-result>
</template>

<script setup lang="ts">
import { computed } from 'vue'

/**
 * 任务结果块：导出完成、批量导入回执、批量操作汇总都用它。
 *
 * 为什么不做成独立页面：这些结果目前都出现在**弹窗里**（导出任务抽屉、批量操作后的提示）。
 * 抽成页面要么占一条路由，要么在弹窗里再套一层布局。先做成组件，
 * 等真出现「独立的导入结果页」再挂路由即可（`el-result` 的 icon 与 el-result 一致）。
 *
 * 和 `ElMessage.success('导出成功')` 的区别：能说清「成功几条、失败几条、失败原因是什么」，
 * 而不是让用户去猜哪几行没导出去。
 */
const props = withDefaults(
  defineProps<{
    /** 与 el-result 的 icon 一致：success / warning / error */
    type?: 'success' | 'warning' | 'error'
    title: string
    description?: string
    /** 结果摘要：成功 N 条 / 失败 M 条 / 任务编号 … */
    items?: { label: string; value: string | number }[]
  }>(),
  { type: 'success', description: '', items: () => [] },
)

defineSlots<{ default?: () => unknown; actions?: () => unknown }>()

const icon = computed(() => props.type)
const items = computed(() => props.items ?? [])
</script>

<style scoped>
.art-result-meta {
  max-width: 460px;
  margin: 0 auto 16px;
  text-align: left;
}

.art-result-body {
  margin-bottom: 16px;
}

.art-result-actions {
  display: flex;
  gap: 8px;
  justify-content: center;
}
</style>
