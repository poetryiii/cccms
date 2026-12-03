<template>
  <ul class="cfg-nav" :class="{ 'is-inline': inline }">
    <li
      v-for="item in items"
      :key="item.name"
      :class="{ 'is-active': item.name === active }"
      @click="emit('select', item.name)"
    >
      <span>{{ item.label }}</span>
      <em>{{ item.count }}</em>
    </li>
  </ul>
</template>

<script setup lang="ts">
defineOptions({ name: 'ConfigNav' })

/**
 * 配置页的「切换一组配置项」列表，两处共用：
 *   - 顶部插件切换（`inline`）：横排、超出容器自己横滑，手机端不用另找展开形态；
 *   - 左侧分组导航：纵排，跟着右侧滚动高亮。
 *
 * 纯展示 + 一个 select 事件，不持有状态：高亮由调用方决定（搜索态要把高亮清掉，
 * 所以 `active` 允许为 null）。
 */
defineProps<{
  items: { name: string; label: string; count: number }[]
  /** 当前高亮项；null = 都不高亮（搜索态跨插件平铺时） */
  active: string | null
  /** 横排（插件切换条）；默认纵排（分组导航） */
  inline?: boolean
}>()

const emit = defineEmits<{ select: [name: string] }>()
</script>

<style scoped>
.cfg-nav {
  padding: 0;
  margin: 0;
  list-style: none;
}

.cfg-nav li {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  height: 36px;
  padding: 0 10px;
  margin-bottom: 2px;
  font-size: 13px;
  color: var(--art-sub);
  cursor: pointer;
  border-radius: calc(var(--art-radius) - 2px);
  transition: all 0.15s ease;
}

.cfg-nav li:hover {
  background: var(--art-hover-bg);
}

.cfg-nav li.is-active {
  font-weight: 600;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

.cfg-nav em {
  font-size: 12px;
  font-style: normal;
  color: var(--art-muted);
}

/* ---- 横排：插件切换条 ---- */
.cfg-nav.is-inline {
  display: flex;
  gap: 2px;
  width: max-content;
}

.cfg-nav.is-inline li {
  margin-bottom: 0;
  white-space: nowrap;
}

/* 手机端：纵排的分组导航也转成横排胶囊条，只在自己的容器里横滑，不撑宽页面 */
@media (max-width: 768px) {
  .cfg-nav {
    display: flex;
    gap: 6px;
    width: max-content;
  }

  .cfg-nav li {
    flex: none;
    gap: 6px;
    height: 30px;
    padding: 0 12px;
    margin-bottom: 0;
    white-space: nowrap;
  }
}
</style>
