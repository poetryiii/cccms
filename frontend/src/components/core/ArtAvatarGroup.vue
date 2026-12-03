<template>
  <!-- 空列表不占位：调用方常把它放在标题行，没数据时不该留一圈空白 -->
  <div v-if="items.length" class="art-avatar-group">
    <el-tooltip v-for="item in shown" :key="item.name" :content="item.name" placement="top">
      <el-avatar :size="size" :src="item.src" :style="item.color ? { backgroundColor: item.color } : undefined">
        {{ initial(item.name) }}
      </el-avatar>
    </el-tooltip>

    <el-popover v-if="rest.length" :width="220" trigger="hover" placement="top">
      <template #reference>
        <el-avatar :size="size" class="art-avatar-group-more">+{{ rest.length }}</el-avatar>
      </template>
      <div class="art-avatar-group-list">
        <div v-for="item in rest" :key="item.name" class="art-avatar-group-row">
          <el-avatar :size="22" :src="item.src">{{ initial(item.name) }}</el-avatar>
          <span class="art-avatar-group-name">{{ item.name }}</span>
        </div>
      </div>
    </el-popover>
  </div>
</template>

<script setup lang="ts">
/**
 * 头像组合：参与人 / 协作者 / 在线用户。
 *
 * 折叠规则：超过 `max` 个后显示 `+N`，悬停列出被折叠的人。
 * 没有头像图时退化到姓名缩写（中文取后两字，如「张三丰」→「三丰」；英文取首字母），
 * 这比统一显示一个灰色人形图标更容易分辨是谁。
 */
import { computed } from 'vue'

export interface ArtAvatarItem {
  /** 姓名（同时用于 tooltip 与缩写），**必须唯一**（列表 key） */
  name: string
  /** 头像地址 */
  src?: string
  /** 退化缩写时的背景色（CSS 颜色） */
  color?: string
}

const props = withDefaults(
  defineProps<{
    items: ArtAvatarItem[]
    /** 最多显示几个，其余折叠成 +N */
    max?: number
    /** 头像尺寸（px） */
    size?: number
  }>(),
  { max: 5, size: 28 },
)

const shown = computed(() => props.items.slice(0, props.max))
const rest = computed(() => props.items.slice(props.max))

const CJK = /[\u4e00-\u9fa5]/

function initial(name: string): string {
  const text = name.trim()
  if (!text) {
    return '?'
  }
  if (CJK.test(text)) {
    return text.slice(-2)
  }
  return text.slice(0, 1).toUpperCase()
}
</script>

<style scoped>
.art-avatar-group {
  display: inline-flex;
  align-items: center;
}

.art-avatar-group :deep(.el-avatar) {
  font-size: 12px;
  border: 2px solid var(--el-bg-color);
}

/* 叠压效果：只对第 2 个及以后元素生效，首个不加负边距 */
.art-avatar-group :deep(.el-avatar + .el-avatar),
.art-avatar-group :deep(.el-popover__reference) {
  margin-left: -8px;
}

.art-avatar-group-more {
  color: var(--art-sub);
  cursor: default;
  background: var(--el-fill-color-light);
}

.art-avatar-group-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 240px;
  overflow-y: auto;
}

.art-avatar-group-row {
  display: flex;
  gap: 8px;
  align-items: center;
}

.art-avatar-group-name {
  overflow: hidden;
  font-size: 13px;
  color: var(--el-text-color-regular);
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
