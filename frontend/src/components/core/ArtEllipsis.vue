<template>
  <el-tooltip :content="display" :disabled="!overflow" placement="top" :show-after="300">
    <span ref="elRef" class="art-ellipsis" :style="lineStyle" @mouseenter="measure">{{ display }}</span>
  </el-tooltip>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

/**
 * 单行 / 多行省略，且**只在真正溢出时才挂 tooltip**。
 *
 * 为什么不用 `el-table` 的 `show-overflow-tooltip`：它只在 `ellipsis` 列里生效，
 * 表格外的普通文本（详情、卡片、抽屉）用不了；而"不分溢出与否一律挂 tooltip"
 * 会让短文本悬停也弹一个同样的框，观感很差。
 */
const props = withDefaults(
  defineProps<{
    text?: string | number | null
    /** 显示几行，超过部分省略 */
    line?: number
    /** 最大宽度（如 '220px'），不传则由父级决定 */
    maxWidth?: string
  }>(),
  { text: '', line: 1, maxWidth: '' },
)

const elRef = ref<HTMLElement>()
const overflow = ref(false)

const display = computed<string>(() => (props.text === null || props.text === undefined ? '' : String(props.text)))

const lineStyle = computed(() => ({
  maxWidth: props.maxWidth || undefined,
  WebkitLineClamp: props.line > 1 ? String(props.line) : undefined,
  whiteSpace: props.line > 1 ? 'normal' : 'nowrap',
}))

function measure(): void {
  const el = elRef.value
  if (!el) {
    return
  }
  overflow.value = props.line > 1 ? el.scrollHeight > el.clientHeight + 1 : el.scrollWidth > el.clientWidth + 1
}

onMounted(measure)
</script>

<style scoped>
.art-ellipsis {
  display: -webkit-box;
  overflow: hidden;
  text-overflow: ellipsis;
  -webkit-box-orient: vertical;
}
</style>
