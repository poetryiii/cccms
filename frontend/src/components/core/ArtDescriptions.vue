<template>
  <el-descriptions :column="effectiveColumn" :border="border" :size="size" :direction="effectiveDirection">
    <el-descriptions-item
      v-for="item in visibleItems"
      :key="item.key"
      :label="item.label"
      :span="effectiveColumn === 1 ? 1 : (item.span ?? 1)"
      :label-class-name="item.labelClass"
      :class-name="item.className"
    >
      <!-- 自定义值的优先级：具名插槽（按 key）→ formatter → 空值占位 → 原值 -->
      <slot :name="`value-${item.key}`" :value="item.value" :item="item">{{ textOf(item) }}</slot>
    </el-descriptions-item>
  </el-descriptions>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useBreakpoint } from '@/composables/useBreakpoint'

/** 一个描述项。键名用 `key` 而不是 `prop`，避免和 el-descriptions 自己的字段混淆 */
export interface DescriptionItem {
  /** 唯一键，同时决定 `<template #value-xxx>` 的插槽名 */
  key: string
  label: string
  value?: unknown
  /** 跨列（默认 1） */
  span?: number
  /** 条件项：返回 false 时整项不渲染（不占位） */
  hidden?: boolean
  /** 值为空时的占位，默认取组件级 emptyText */
  emptyText?: string
  /** 值格式化（枚举转文案、时间格式化等）；与插槽二选一 */
  formatter?: (value: unknown) => string
  labelClass?: string
  className?: string
}

/**
 * 详情展示的统一外壳。
 *
 * 为什么值得抽：`el-descriptions` 在本项目里手写了 9 个文件，每处都在重复三件事 ——
 * 空值兜底 `|| '-'`、`label` 包 `t()`、枚举值手工转成 `el-tag`。
 * 抽出来后新增一个字段只改一处，也不会出现「这页兜底了、那页显示 undefined」。
 *
 * 刻意不做「业务对象直接当 items 传」的泛型花活：items 都是页面里 `computed` 出来的，
 * 显式写 `key / label / value` 更好读，也能让 `vue-tsc` 少做一次深度推导。
 */
const props = withDefaults(
  defineProps<{
    items: DescriptionItem[]
    /** 每行几列（与 el-descriptions 一致，默认 3） */
    column?: number
    border?: boolean
    size?: 'large' | 'default' | 'small'
    direction?: 'horizontal' | 'vertical'
    /** 全局空值占位 */
    emptyText?: string
  }>(),
  { column: 3, border: true, size: 'default', direction: 'horizontal', emptyText: '-' },
)

const { isMobile } = useBreakpoint()

/**
 * 窄屏降级：3 列横排 → 1 列竖排。
 *
 * 375px 屏上 3 列意味着每组 label + value 只有约 100px，URL、时间戳、长标题
 * 不是溢出就是被压成好几行 —— 「详情页能打开但读不下来」的主要原因就在这里。
 * 竖向（label 在上、value 在下）是小屏展示键值对的唯一合理形态。
 *
 * 强制 1 列而**不**去读页面的 `column`：页面声明的是「桌面该几列」，
 * 手机上无论声明几列都不成立。
 */
const effectiveColumn = computed(() => (isMobile.value ? 1 : props.column))
const effectiveDirection = computed(() => (isMobile.value ? 'vertical' : props.direction))

const visibleItems = computed(() => props.items.filter((item) => !item.hidden))

function textOf(item: DescriptionItem): string {
  if (item.formatter) {
    return item.formatter(item.value)
  }
  const value = item.value
  if (value === null || value === undefined || value === '') {
    return item.emptyText ?? props.emptyText
  }
  return String(value)
}
</script>
