import { createRouter, createWebHashHistory, type RouteRecordRaw } from 'vue-router'
import { ElMessageBox } from 'element-plus'
import { getToken, restoreSession } from '@/utils/auth'
import { ROUTE_PROGRESS, progressDone, progressStart } from '@/utils/progress'
import { newAction, resetTrace } from '@/utils/trace'
import { translateTitle } from '@/locales/title'
import { t } from '@/locales'
import { useAppStore } from '@/stores/app'
import { useUserStore } from '@/stores/user'
import { useMenuStore } from '@/stores/menu'
import { resetAllStores } from '@/stores/scope'
import { enqueueTrack, flushTrack, resetTrack } from '@/api/track'
import { disconnectRealtime } from '@/composables/useRealtime'
import type { MenuNode } from '@/api/types'

// 进度条配置与并发计数统一在 @/utils/progress（与 HTTP 请求、附件上传共用一条进度条）

const APP_TITLE = 'CCCMS 管理系统'

/**
 * 不计入「菜单访问」的路径。
 *
 * 登录 / 403 / 404 / 首页跳转都是路由层面的落点，不是菜单：混进统计会让
 * 「零访问菜单」永远为 0，也就看不出真正没人用的功能。
 */
const MENU_TRACK_EXEMPT = new Set(['/login', '/403', '/404', '/'])

/**
 * 页面组件自动注册：菜单 component 字段（如 `cccms/user/index`）→ `src/pages/cccms/user/index.vue`。
 *
 * 这里必须用**相对模式**（`../pages/...`）而不是根开头的 `/src/pages/...`：
 * 后者在 Windows 下会被 Vite 展开成「相对路径 + 盘符绝对路径」的畸形 specifier
 * （`../../../../../../../d:/.../src/pages/xxx.vue`），rollup 解析不了，
 * 表现为 `vite build` 直接失败、vitest 里凡是 import 了本文件的套件全都加载不了。
 * 相对模式的 key 也相对本文件，所以下面的拼接前缀要一起改。
 */
const pageModules = import.meta.glob('../pages/**/*.vue')

function resolveComponent(component: string) {
  return pageModules[`../pages/${component}.vue`]
}

const routes: RouteRecordRaw[] = [
  {
    path: '/login',
    name: 'login',
    component: () => import('@/pages/cccms/login/index.vue'),
    meta: { public: true, title: 'core.route.login' },
  },
  {
    path: '/',
    name: 'layout',
    component: () => import('@/layouts/BasicLayout.vue'),
    redirect: '/dashboard',
    children: [
      {
        path: 'dashboard',
        name: 'dashboard',
        component: () => import('@/pages/cccms/dashboard/index.vue'),
        // 标题与菜单里的「工作台」保持一致（面包屑 / 标签页 / document.title 都取这里）
        meta: { title: 'core.route.dashboard', icon: 'icon-home' },
      },
      {
        path: 'profile',
        name: 'profile',
        component: () => import('@/pages/cccms/profile/index.vue'),
        // 个人中心是静态路由（不写进 db/menu.php），所以不会出现在左侧菜单里；
        // 入口在右上角用户下拉。
        meta: { title: 'core.route.profile', icon: 'icon-user' },
      },
    ],
  },
  {
    path: '/403',
    name: 'forbidden',
    component: () => import('@/pages/cccms/error/403.vue'),
    // 注意：这里**不能**标 public，更**不能**带 meta.node。
    // 守卫会对带 node 的动态路由做权限校验，403 页若也带 node 且校验不通过，
    // 就会「跳 403 → 403 自己又校验失败 → 再跳 403」形成无限重定向。
    // 不标 public 是为了保持与 404 兜底同样的语义：刷新首帧仍会先落到 404 兜底，
    // 由守卫完成动态路由注册后再按 path 重新导航到 /403。
    meta: { title: 'core.route.forbidden' },
  },
  {
    // 500 与 403 同构：静态路由、不带 node、不标 public。
    // 前端不主动跳它，留给「后端整体不可用」时由网关/运维指过来，或页面自己 push('/500')。
    path: '/500',
    name: 'serverError',
    component: () => import('@/pages/cccms/error/500.vue'),
    meta: { title: 'core.route.serverError' },
  },
  {
    path: '/:pathMatch(.*)*',
    name: 'notFound',
    component: () => import('@/pages/cccms/error/404.vue'),
    // 注意：这里**不能**标 public。
    // 刷新页面时首帧一定先落到这个兜底路由（动态路由尚未注册），
    // 若守卫因为它 public 就提前返回，就会跳过动态路由注册，把「刷新」误判成 404。
    meta: { title: 'core.route.notFound' },
  },
]

const router = createRouter({
  history: createWebHashHistory(),
  routes,
})

let dynamicAdded = false
/** router.addRoute 返回的移除函数，登出时用来清理，避免换账号后残留旧权限路由 */
let removeDynamicRoutes: Array<() => void> = []

function buildRoutes(menus: MenuNode[]): RouteRecordRaw[] {
  const out: RouteRecordRaw[] = []
  const walk = (list: MenuNode[]) => {
    for (const m of list) {
      // 只有 type=2（菜单）且声明了 component 的才注册为路由；目录本身不产生路由
      if (m.type === 2 && m.component) {
        const comp = resolveComponent(m.component)
        if (comp) {
          out.push({
            path: (m.path || '').replace(/^\//, ''),
            name: m.node || `menu-${m.id}`,
            component: comp,
            meta: { title: m.title, icon: m.icon, node: m.node },
          })
        }
      }
      if (m.children?.length) {
        walk(m.children)
      }
    }
  }
  walk(menus)
  return out
}

function addDynamicRoutes(menus: MenuNode[]): void {
  removeDynamicRoutes = buildRoutes(menus).map((route) => router.addRoute('layout', route))
  dynamicAdded = true
}

/** 登出 / 换账号时调用：清掉动态路由，允许下次重新注册 */
export function resetDynamicRoutes(): void {
  removeDynamicRoutes.forEach((remove) => remove())
  removeDynamicRoutes = []
  dynamicAdded = false
}

/**
 * 重新拉取菜单与当前用户权限，并重挂动态路由。
 *
 * 后台「同步菜单 / 同步按钮节点」后调用：让侧边栏与按钮权限立刻反映新节点，
 * 不必再手动刷新页面。
 */
export async function reloadMenus(): Promise<void> {
  resetDynamicRoutes()
  const menuStore = useMenuStore()
  addDynamicRoutes(await menuStore.load())
  await useUserStore().fetchProfile()
}

router.beforeEach(async (to) => {
  // 覆盖守卫里的异步加载：拉用户信息、菜单与路由懒加载组件都算在进度条内
  progressStart(ROUTE_PROGRESS)

  // 内存令牌为空不等于未登录：刷新页面后先尝试用 HttpOnly Cookie 恢复会话
  // （成功则补回内存副本，继续走正常流程；失败且目标非 public 页才去登录）
  if (!getToken() && !(await restoreSession()) && !to.meta.public) {
    return { path: '/login', query: { redirect: to.fullPath } }
  }

  // 公开页（/login）到这里直接放行：没有令牌时后面的 fetchProfile()
  // 必然 401，catch 里再重定向回 /login 又触发下一次导航 → 再 fetchProfile()，
  // 形成「请求 → 401 → 重定向 → 再请求」的死循环，登录页会一直发请求并不停弹「未登录」。
  // 用户信息 / 菜单 / 节点权限只有非公开页才需要，登录成功后跳转时再走正常分支。
  if (to.meta.public) {
    return true
  }

  const user = useUserStore()
  if (!user.profile) {
    try {
      await user.fetchProfile()
    } catch {
      // 非 401 的失败（500 / 超时 / 断网）：令牌仍留在本地的话，跳 /login 会命中
      // 上面「已登录」分支又回到这里拉 profile，失败后再跳 /login —— 守卫自循环，
      // 登录页永远打不开。reset() 会连令牌一起清掉，让下一次导航走「未登录」分支。
      user.reset()
      return { path: '/login', query: { redirect: to.fullPath } }
    }
  }

  // 强制改密（默认账号首登 / 被管理员重置）：除个人中心外一律拉回 /profile。
  // 后端 CheckLogin 同样会拦（403/20008），这里先一步，免得用户先看到一堆报错。
  if (user.mustChangePassword && to.path !== '/profile') {
    return { path: '/profile', replace: true }
  }

  if (!dynamicAdded) {
    const menuStore = useMenuStore()
    try {
      addDynamicRoutes(await menuStore.load())
    } catch {
      // 菜单拉取失败**不能**标记为已注册：那样一次瞬时 500 会让整个会话再也注册不到动态路由，
      // 之后每个菜单都落 404，只能刷新或重登。这里放行当前导航（落 404 兜底），
      // 不置 dynamicAdded，下次导航会再试一次；`menuStore.load()` 自身有并发去重，不会打爆接口。
      return true
    }
    // 动态路由注册完成后，按「路径」重新导航一次。
    //
    // 注意这里**不能**写成 `{ ...to, replace: true }`：
    // 刷新时首帧匹配到的是 404 兜底路由，`to.name` 就是 'notFound'，
    // 而 vue-router 解析 location 时 `name` 优先于 `path`，
    // 结果会被再解析回兜底路由 —— 表现就是「动态路由明明注册了，刷新还是 404」。
    // 所以这里只带 path/query/hash，强制按路径重新匹配。
    return { path: to.path, query: to.query, hash: to.hash, replace: true }
  }

  // 动态路由已注册（含上面按 path 重新导航后的那次执行）：做节点级权限校验。
  // `v-auth` 只管按钮显隐，直接输入 URL 过去要靠后端 403 才拦得住；
  // 这里提前用 meta.node（buildRoutes 写入的菜单 slug）在路由层拦一次。
  //
  // 判据用 hasAuthOrChild 而不是 hasAuth：授权页通常只勾菜单下的按钮，菜单 slug 本身
  // 不在 permissions 里，精确匹配会把本该能进的人挡在 403（后端菜单接口是按
  // 「有可见按钮 → 祖先可见」下发的，两边必须同口径）。接口侧仍走精确 slug，不放宽写权限。
  //
  // 防循环：403 路由自身**不能**带 meta.node（见上方路由注册处注释），
  // 所以跳过去之后 to.meta.node 为空，会直接放行，不会再次重定向。
  // meta.node 为空（/dashboard、/profile、404 兜底、/403 本身）一律不校验。
  // 超管直通由 hasAuthOrChild() 内部处理。
  const node = to.meta.node
  if (typeof node === 'string' && node && !user.hasAuthOrChild(node)) {
    return { path: '/403', replace: true }
  }

  return true
})

router.afterEach((to) => {
  progressDone(ROUTE_PROGRESS)
  syncDocumentTitle(String(to.meta.title ?? ''))
  // 进入新页面 = 新的一次操作：页面加载的并发请求归到同一条链路里，
  // 不会和上一个页面的操作混在一起（session 不动，它只随刷新变化）
  newAction()
  // 菜单访问埋点：`target` 用路由 path（与 sys_menu.path 同口径），
  // 统计侧据此回答「哪个菜单一周没人用」。登录页/错误页不算业务菜单，不上报。
  if (!MENU_TRACK_EXEMPT.has(to.path)) {
    enqueueTrack({ event: 'menu_view', path: to.path, target: to.path })
  }
})

/**
 * 刷新浏览器标签标题。
 *
 * `meta.title` 有两种取值：前端静态路由的 i18n key（`core.route.dashboard`）与后端下发的
 * 已翻译菜单标题，交给 `translateTitle()` 统一处理。切换语言后需要再调一次 ——
 * afterEach 只在导航时触发，不会因语言变化重跑。
 */
export function syncDocumentTitle(title: string): void {
  // 站点名取自后台配置 system.name
  const appName = useAppStore().systemName || APP_TITLE
  const label = translateTitle(title)
  document.title = label ? `${label} - ${appName}` : appName
}

router.onError((error) => {
  progressDone(ROUTE_PROGRESS)

  /*
   * 发版后旧页面加载新 chunk 会 404：文件名带 hash，部署时旧的已被覆盖。
   * 浏览器抛的是 `Failed to fetch dynamically imported module`（Chrome）
   * 或 `Importing a module script failed`（Safari）。
   *
   * 以前这里只收进度条，用户看到的是「点了菜单没反应」，比报错更难排查。
   * 现在明确告诉用户「系统刚更新，需要刷新」，一键重载即可。
   */
  const message = String(error instanceof Error ? error.message : error)
  if (!/Failed to fetch dynamically imported module|Importing a module script failed/i.test(message)) {
    return
  }
  ElMessageBox.confirm(t('core.update.chunkLost'), t('core.update.title'), {
    confirmButtonText: t('core.update.reload'),
    showCancelButton: false,
    type: 'warning',
  }).then(
    () => window.location.reload(),
    () => {},
  )
})

/** 退出登录后统一清理（实时连接 + 路由 + 链路上下文 + 账号级 store） */
export function resetAfterLogout(): void {
  // 推送连接绑定的是**上一个令牌**的 userId（`connectRealtime()` 是单例，已有连接时直接
  // 返回）。不断开的话：换账号登录后仍连在旧账号的频道上，收不到自己的角标；旧账号被
  // 「整用户踢下线」时（不带 jti）还会把新登录的会话一起登出。
  disconnectRealtime()
  resetDynamicRoutes()
  // 账号级 store（user / menu / notice / exportTask / worktab）走登记表，顺序与新增
  // store 的登记见 `stores/scope.ts`：这里不再逐个点名，避免漏清一个就残留上一个账号的数据。
  resetAllStores()
  // 队列里可能还压着上一个账号的菜单访问：先把这段会话送出去，再丢掉残留
  flushTrack()
  resetTrack()
  // 链路 ID 不能跨账号复用：否则换账号后的请求会落进上一个人的链路
  resetTrace()
}

export default router
