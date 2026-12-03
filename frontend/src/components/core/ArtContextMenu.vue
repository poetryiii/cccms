<script lang="ts">
/**
 * 右键菜单的一项。
 *
 * 用「数组 + command」而不是纯插槽，是因为右键菜单几乎都是同一套样式与行为
 * （悬停高亮、危险色、分割线、点击即关），用插槽就得在每个页面重新拼一遍；
 * 真要放控件（如「移动到…」里的树）也留着默认插槽。
 */
export interface ArtContextMenuItem {
  /** 回传给 `@command` 的标识 */
  key: string
  /** 菜单文案（已翻译） */
  label: string
  /** RemixIcon 名字（`icon-xxx` / `ri-xxx-line` 都行），不传则不显示图标 */
  icon?: string
  /** 危险操作：红色文字（删除、下线、强制退出） */
  danger?: boolean
  /** 禁用：灰显且不可点 */
  disabled?: boolean
  /** 在它上方画一条分割线（第一项上不会画） */
  divided?: boolean
  /**
   * 是否显示，默认 `true`。
   *
   * 权限控制用它而不是 `v-if`：菜单项是数据驱动的，模板里没有对应元素可挂指令。
   * 页面写成 `visible: hasAuth('cccms:file:delete')` 即可。
   */
  visible?: boolean
}
</script>

<template>
  <div class="art-ctx-menu-list">
    <template v-for="(item, index) in shownItems" :key="item.key">
      <div v-if="item.divided && index > 0" class="art-ctx-menu-divider" />
      <button
        type="button"
        class="art-ctx-menu-item"
        :class="{ 'is-danger': item.danger }"
        :disabled="item.disabled"
        @click="onClick(item)"
      >
        <ArtIcon v-if="item.icon" :name="item.icon" class="art-ctx-menu-icon" />
        <span class="art-ctx-menu-label">{{ item.label }}</span>
      </button>
    </template>
    <!-- 需要放控件时用默认插槽；记得给容器加 data-context-keep-open，否则点一下菜单就关了 -->
    <slot />
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import ArtIcon from './ArtIcon.vue'

const props = defineProps<{
  /** 菜单项（`visible: false` 的不渲染） */
  items: ArtContextMenuItem[]
}>()

const emit = defineEmits<{
  command: [key: string]
}>()

const shownItems = computed(() => props.items.filter((item) => item.visible !== false))

/** 禁用项不派发 command：`disabled` 只挡原生点击，键盘/程序触发时还得自己拦一道 */
function onClick(item: ArtContextMenuItem): void {
  if (item.disabled) {
    return
  }
  emit('command', item.key)
}
</script>

<style scoped>
.art-ctx-menu-list {
  min-width: 132px;
}

.art-ctx-menu-divider {
  height: 1px;
  margin: 4px 0;
  background: var(--el-border-color-lighter);
}

.art-ctx-menu-item {
  display: flex;
  gap: 8px;
  align-items: center;
  width: 100%;
  height: 30px;
  padding: 0 12px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  text-align: left;
  cursor: pointer;
  background: transparent;
  border: 0;
}

.art-ctx-menu-item:hover:not(:disabled) {
  color: var(--el-color-primary);
  background: var(--art-hover-bg);
}

.art-ctx-menu-item.is-danger {
  color: var(--el-color-danger);
}

.art-ctx-menu-item:disabled {
  color: var(--el-text-color-disabled);
  cursor: not-allowed;
  background: transparent;
}

.art-ctx-menu-icon {
  flex: 0 0 auto;
  font-size: 14px;
}

.art-ctx-menu-label {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
