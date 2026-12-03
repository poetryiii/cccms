<template>
  <div class="layout">
    <LayoutSidebar :collapsed="collapsed" :mobile="isMobile" />
    <div v-if="isMobile && !collapsed" class="layout-mask" @click="collapsed = true" />
    <div class="layout-main">
      <LayoutHeader v-model:collapsed="collapsed" />
      <!-- 多标签页开关：只看本地主题设置（默认显示），不再读后台 ui.tags_view -->
      <LayoutTagbar v-if="showTagbar" />
      <LayoutContent />
    </div>
    <!-- 全局水印（后台「配置管理 → 水印」开启后叠加，不拦截交互） -->
    <Watermark />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useMediaQuery } from '@vueuse/core'
import { ElMessage } from 'element-plus'
import { useI18n } from 'vue-i18n'
import Watermark from '@/components/Watermark.vue'
import LayoutSidebar from './components/LayoutSidebar.vue'
import LayoutHeader from './components/LayoutHeader.vue'
import LayoutTagbar from './components/LayoutTagbar.vue'
import LayoutContent from './components/LayoutContent.vue'
import { useNoticeStore } from '@/stores/notice'
import { useSettingStore } from '@/stores/setting'
import { useUserStore } from '@/stores/user'
import { useWorktabStore } from '@/stores/worktab'
import { tokenJti, useRealtime } from '@/composables/useRealtime'
import { useTokenRenew } from '@/composables/useTokenRenew'
import { useVersionCheck } from '@/composables/useVersionCheck'
import { resetAfterLogout } from '@/router'
import { getToken } from '@/utils/auth'

const { t } = useI18n({ useScope: 'global' })
const route = useRoute()
const router = useRouter()
const worktab = useWorktabStore()
const noticeStore = useNoticeStore()
const userStore = useUserStore()
const setting = useSettingStore()
const realtime = useRealtime()

/**
 * 实时推送（F9）在布局层启动：整个后台只连一条 SSE，与具体页面无关。
 *
 * 收不到也不影响可用性 —— 未读数、任务状态本来就有接口拉取，推送只负责「立刻」。
 */
onMounted(() => {
  realtime.connect()

  realtime.on('notice', () => {
    void noticeStore.refreshUnread()
  })

  realtime.on('logout', (data) => {
    const targetJti = String(data.jti ?? '')
    // 用内存里的令牌而不是 store 里那份快照：滑动续期每次都会换新 jti，
    // store 里的 `token` 还停在登录时那个，拿它比会把「踢我」当成「踢别人」而忽略。
    const current = getToken()
    const mine = tokenJti(current)
    // 单会话踢人：只登出被踢的那个令牌，同账号在别的设备上的会话不受影响
    if (targetJti !== '' && mine !== '' && targetJti !== mine) {
      return
    }

    ElMessage.warning(t('core.layout.kickedOffline'))
    void router.replace('/login')
    // 会话令牌经 HttpOnly Cookie 携带（JS 清不掉也不需要清）：这里先清内存态，
    // 登出请求依然带着有效会话，服务端能精确作废 jti 并下发过期 Cookie。
    resetAfterLogout()
    void userStore.logout()
  })
})

const isMobile = useMediaQuery('(max-width: 900px)')
/** 手机竖屏（比 isMobile 更窄一档）：页签栏在这里默认不渲染 */
const isPhone = useMediaQuery('(max-width: 768px)')
/** 移动端的抽屉开合：与桌面折叠分开，互不污染本地偏好 */
const mobileCollapsed = ref(true)

/**
 * 侧栏折叠。
 *
 * 桌面端读写 `cccms_theme.sidebarCollapsed`：收起是**长期偏好**，刷新后应当保持；
 * 移动端只影响遮罩抽屉，不写本地存储（否则在窄窗口里点一下收起，
 * 回到桌面的大屏也变收起了）。
 */
const collapsed = computed<boolean>({
  get: () => (isMobile.value ? mobileCollapsed.value : setting.theme.sidebarCollapsed),
  set: (value) => {
    if (isMobile.value) {
      mobileCollapsed.value = value
    } else {
      setting.setSidebarCollapsed(value)
    }
  },
})

/**
 * 页签栏是否显示。
 *
 * 由「用户本地偏好」+「是否手机」共同决定（默认显示），不再读后台 `ui.tags_view`：
 * 运维关掉多标签页时，用户仍可在设置里给自己打开，反之亦然。
 *
 * 手机竖屏下一律不渲染：页签栏固定占 40px（约 6% 屏高），而它的价值（多页并行切换）
 * 在手机上远不如这 40px 的表格可见行数重要 —— 返回手势和路由本身就能回退。
 */
const showTagbar = computed(() => setting.theme.tabsView !== 'hide' && !isPhone.value)

/** 移动端默认收起为抽屉，切回桌面端用回本地偏好 */
watch(
  isMobile,
  (value) => {
    mobileCollapsed.value = value
  },
  { immediate: true },
)

// 前端发版检测：常驻系统不刷新是常态，发版后旧页面点新菜单会静默 404
useVersionCheck()

// 令牌滑动续期：后端只在收到请求时才换新令牌，页面挂着不动就会满 2 小时后被踢回登录页
useTokenRenew()

/** 路由变化 → 登记标签页（keep-alive 的 include 依据标签页生成） */
watch(
  () => route.path,
  () => {
    if (!route.name || route.name === 'notFound' || route.meta.public) {
      return
    }
    worktab.setActive(route.path)
    worktab.addTab({
      path: route.path,
      name: String(route.name),
      title: (route.meta.title as string) || String(route.name),
      icon: route.meta.icon as string | undefined,
    })
  },
  { immediate: true },
)
</script>

<style scoped>
.layout {
  display: flex;
  height: 100vh;
  /*
   * 移动浏览器地址栏收放时 `100vh` **不会**跟着变（它按最大可视高度算），
   * 底部会被地址栏/工具栏裁掉一块 —— 手机上被裁的正好是分页和操作按钮。
   * `dvh` 才是「当前可视高度」，不支持的旧浏览器回落到上面的 100vh。
   */
  height: 100dvh;
  overflow: hidden;
  background: var(--art-body-bg);
}

.layout-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.layout-mask {
  position: fixed;
  inset: 0;
  z-index: 1000;
  background: rgb(0 0 0 / 45%);
}
</style>
