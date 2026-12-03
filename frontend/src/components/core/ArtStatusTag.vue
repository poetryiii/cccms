<template>
  <el-tag v-if="hit" :type="hit[0]" :effect="effect" :round="round" :size="size">{{ hit[1] }}</el-tag>
  <!-- 未命中枚举时回落成中性标签并显示原值：后端新增状态值时不该白屏，也不该悄悄消失 -->
  <el-tag v-else type="info" :effect="effect" :round="round" :size="size">{{ display }}</el-tag>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { TagProps } from 'element-plus'

/** 一个状态值的映射：`[标签类型, 文案]`。用元组而不是对象，页面里一行写得下 */
export type StatusMeta = readonly [type: TagProps['type'], label: string]

const props = withDefaults(
  defineProps<{
    /** 原始值（数字 / 字符串 / 布尔） */
    value?: string | number | boolean | null
    /** 值 → 标签映射表，键会被转成字符串比较 */
    map: Record<string, StatusMeta>
    /** 与 el-tag 保持一致，默认沿用项目现有写法 */
    effect?: TagProps['effect']
    round?: boolean
    size?: TagProps['size']
    /** 空值占位 */
    emptyText?: string
  }>(),
  { value: null, effect: 'light', round: true, size: 'default', emptyText: '-' },
)

const display = computed<string>(() => {
  const value = props.value
  if (value === null || value === undefined || value === '') {
    return props.emptyText
  }
  return String(value)
})

const hit = computed<StatusMeta | null>(() => props.map[display.value] ?? null)
</script>
