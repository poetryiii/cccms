<template>
  <el-tooltip :content="copied ? t('core.common.copied') : t('core.common.copy')" placement="top">
    <span class="art-copyable" role="button" tabindex="0" @click="copy" @keydown.enter.prevent="copy">
      <slot>{{ value }}</slot>
      <el-icon class="art-copyable-icon" :size="12">
        <i v-if="copied" class="ri-check-line" />
        <i v-else class="ri-file-copy-line" />
      </el-icon>
    </span>
  </el-tooltip>
</template>

<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { copyText } from '@/utils/clipboard'

/**
 * 点击复制（用户 ID、账号 ID、链路 ID 这类字段到处都要）。
 *
 * 复用 `utils/clipboard.ts`：它已带 http 环境下的 `execCommand` 兜底，
 * 比各页面自己写一份 `navigator.clipboard` 可靠 —— 内网常是 http，直接调 clipboard API 会静默失败。
 */
const props = withDefaults(defineProps<{ value: string; /** 复制成功后图标保持打勾的时长 */ duration?: number }>(), {
  duration: 1500,
})

const { t } = useI18n({ useScope: 'global' })
const copied = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined

async function copy(): Promise<void> {
  if (!props.value) {
    return
  }
  await copyText(props.value)
  copied.value = true
  clearTimeout(timer)
  timer = setTimeout(() => {
    copied.value = false
  }, props.duration)
}

onBeforeUnmount(() => clearTimeout(timer))
</script>

<style scoped>
.art-copyable {
  display: inline-flex;
  gap: 4px;
  align-items: center;
  cursor: pointer;
}

.art-copyable-icon {
  color: var(--art-muted);
}

.art-copyable:hover .art-copyable-icon {
  color: var(--el-color-primary);
}
</style>
