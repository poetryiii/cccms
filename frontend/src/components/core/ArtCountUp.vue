<template>
  <span class="art-count-up">
    <span v-if="prefix" class="art-count-up-affix">{{ prefix }}</span>
    <span class="art-count-up-value">{{ text }}</span>
    <span v-if="suffix" class="art-count-up-affix">{{ suffix }}</span>
  </span>
</template>

<script setup lang="ts">
/**
 * 数字滚动（Dashboard 卡片、统计条）。
 *
 * 用 `@vueuse/core` 的 `useTransition`（已在依赖里）做插值，不引 countup.js：
 * 后者 12 KB 只为做一次缓动，而这里的缓动曲线本来就要跟项目其它动画保持一致。
 *
 * 两点值得注意：
 *  - 千分位/小数位交给 `Intl.NumberFormat`，滚动过程中小数位不会在 `1` 和 `1.20` 之间跳；
 *  - 系统开了「减少动效」时直接跳到终值 —— 统计数字一路跳变对前庭敏感用户很不友好。
 */
import { computed, ref, watch } from 'vue'
import { usePreferredReducedMotion, useTransition } from '@vueuse/core'

const props = withDefaults(
  defineProps<{
    /** 目标值 */
    value: number
    /** 动画时长（ms） */
    duration?: number
    /** 小数位（0 = 整数；固定位数，滚动时不会忽长忽短） */
    decimals?: number
    /** 前缀（如 `¥`） */
    prefix?: string
    /** 后缀（如 `%`、`万元`） */
    suffix?: string
    /** 是否千分位，默认开 */
    separator?: boolean
  }>(),
  { duration: 800, decimals: 0, prefix: '', suffix: '', separator: true },
)

const reducedMotion = usePreferredReducedMotion()

const target = ref(0)
/** 插值中的当前值 */
const animated = useTransition(target, {
  duration: computed(() => props.duration),
  transition: [0.16, 1, 0.3, 1],
  disabled: computed(() => reducedMotion.value === 'reduce'),
})

watch(
  () => props.value,
  (value) => {
    const next = Number(value)
    target.value = Number.isFinite(next) ? next : 0
  },
  { immediate: true },
)

const formatter = computed(
  () =>
    new Intl.NumberFormat(undefined, {
      minimumFractionDigits: props.decimals,
      maximumFractionDigits: props.decimals,
      useGrouping: props.separator,
    }),
)

const text = computed(() => formatter.value.format(animated.value))
</script>

<style scoped>
.art-count-up {
  display: inline-flex;
  align-items: baseline;
  font-variant-numeric: tabular-nums;
}

.art-count-up-affix {
  font-size: 0.75em;
  color: var(--art-sub);
}

.art-count-up-affix:first-child {
  margin-right: 1px;
}

.art-count-up-affix:last-child {
  margin-left: 2px;
}
</style>
