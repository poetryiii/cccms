<template>
  <i :class="iconClass" />
</template>

<script setup lang="ts">
/**
 * 按名字渲染 RemixIcon（只渲染图标本身，外层自行用 <el-icon> 包裹或控制字号）。
 *
 *   <el-icon><ArtIcon name="icon-user" /></el-icon>
 *   <ArtIcon name="ri-user-line" />
 *
 * 首屏用的是**子集字体**（`scripts/build-icon-font.mjs` 按源码用量生成，约 5 KB）。
 * 名字还可能来自构建期看不到的地方 —— 数据库里的菜单图标、图标选择器现场挑的 ——
 * 一旦遇到子集外的名字，这里顺手把全量字体按需拉进来（只拉一次），否则界面上会是一个空方块。
 */
import { computed, watchEffect } from 'vue'
import { resolveIcon } from '@/utils/icon'
import { ensureFullIconFont, isFullIconFontReady, isIconInSubset } from '@/utils/iconFont'

const props = defineProps<{ name?: string }>()

const iconClass = computed(() => resolveIcon(props.name))

watchEffect(() => {
  const cls = iconClass.value
  if (!isFullIconFontReady() && !isIconInSubset(cls)) {
    void ensureFullIconFont()
  }
})
</script>
