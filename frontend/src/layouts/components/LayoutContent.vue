<template>
  <div class="layout-content">
    <div class="layout-content-inner">
      <router-view v-slot="{ Component, route }">
        <!-- 过渡名来自主题设置（滑入 / 淡入 / 无）；选「无」时只是没有过渡帧，
             `mode="out-in"` 仍然保证不会同时挂两份页面 -->
        <transition :name="transitionName" mode="out-in" appear>
          <!--
            max 必须 ≥ 页签数量：include 才是真正的约束（只有打开的页签才缓存），
            写死一个更小的数会让第 16 个页签起「最早的实例被 LRU 静默销毁」——
            切回那个页签时筛选、滚动位置、未提交的表单全丢，还会重新发一次请求。
          -->
          <keep-alive :include="worktab.cached" :max="Math.max(worktab.tabs.length, 1)">
            <component :is="Component" :key="worktab.keyOf(route.path)" />
          </keep-alive>
        </transition>
      </router-view>
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * 内容区：keep-alive 的 include 取「已打开标签的组件名」，
 * 于是关闭标签 = 从名单移除 = 实例真正销毁，内存不会无限增长。
 *
 * 组件 key 由 worktab.keyOf(path) 生成（路径 + 刷新序号）：只改 include 无法让
 * 正在显示的实例重新挂载，「刷新」还需要 key 变化配合，详见 worktab.refresh()。
 *
 * 注意：页面组件必须用 `defineOptions({ name: '<菜单 slug>' })` 声明组件名，
 * 否则 include 匹配不上（页面文件都叫 index.vue，推断出的名字会互相撞车）。
 *
 * 还有一条同样硬的约束：**页面模板必须是单根元素**。
 *
 * 若在 `<template>` 顶层先写一段注释（或任何第二个节点），页面就成了多根
 * （Fragment）组件，而 `mode="out-in"` 的 `<Transition>` 处理不了多根子节点。
 * 现象很有迷惑性：**点菜单切页时 URL 变了但内容区一片空白，按 F5 刷新却能正常加载**
 * —— 因为 F5 走的是初始挂载（不经过 out-in 的「先离开、再进入」状态机），
 * 而 SPA 切页必须走完整的离开 → 进入流程。排查时容易误判成路由或接口问题。
 *
 * 顶层说明文字请写进根元素内部（`<div>` 里第一行即可）。
 *
 * 内容区自身不滚动，滚动交给页面：列表页用 .art-fill，普通页用 .art-scroll。
 */
import { computed } from 'vue'
import { useSettingStore } from '@/stores/setting'
import { useWorktabStore } from '@/stores/worktab'

const worktab = useWorktabStore()
const setting = useSettingStore()

/** 页面切换动画：`fade-slide`（默认）/ `fade` / `none`，定义见 assets/styles/app.css */
const transitionName = computed(() => setting.theme.transition)
</script>

<style scoped>
.layout-content {
  flex: 1;
  min-height: 0;
  overflow: hidden;
}

.layout-content-inner {
  width: 100%;
  max-width: var(--art-container-width);
  height: 100%;
  padding: var(--art-content-padding);
  margin: 0 auto;
}

/*
 * 窄屏（≤900px）：滚动条从「表体内部」上提到内容区。
 *
 * 桌面靠 `.art-fill` 撑满一屏、表格内部滚动；手机竖屏里那套高度链会把表体压到几十像素
 * （搜索卡 + 工具栏 + 分页都是 flex-shrink: 0），所以窄屏改成「内容撑开 + 内容区滚动」，
 * 与 `.art-scroll` 页面的行为统一。`.art-fill` 的高度降级见 assets/styles/app.css。
 */
@media (max-width: 900px) {
  .layout-content {
    overflow-x: hidden;
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
  }

  .layout-content-inner {
    height: auto;
    /* 至少铺满一屏：短页面（如 403/404）背景不会上下割裂 */
    min-height: 100%;
    /* 底部安全区：iPhone 的 Home 指示条会盖住分页和操作按钮 */
    padding-bottom: calc(var(--art-content-padding) + env(safe-area-inset-bottom, 0px));
  }

  /*
   * 例外：页面自己声明「窄屏也要在卡片内部滚动」时（根节点带 `.art-fill--keep-scroll`，
   * 见 assets/styles/app.css），内容区不接管滚动条 —— 否则外层和内层两个滚动容器打架，
   * 内层（如系统配置的配置项列表）永远滚不动，因为它的高度已经被外层整页滚动撑开了。
   *
   * 用 `:global()` 整条逃出 scoped 作用域：`:has()` 的匹配对象（页面根节点）不是本组件的
   * 元素，带上 data-v 反而会因为「根节点是否继承父作用域」这种隐式行为时灵时不灵。
   */
  :global(.layout-content:has(.art-fill--keep-scroll)) {
    overflow-y: hidden;
  }

  :global(.layout-content:has(.art-fill--keep-scroll) .layout-content-inner) {
    height: 100%;
    min-height: 0;
  }
}
</style>
