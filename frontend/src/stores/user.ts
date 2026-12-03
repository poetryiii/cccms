import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { clearToken, getToken, markSessionRestorePending, setToken } from '@/utils/auth'
import { login as loginApi, logout as logoutApi, me as meApi, type LoginParams, type Profile } from '@/api/auth'

export const useUserStore = defineStore('user', () => {
  const token = ref<string>(getToken())
  const profile = ref<Profile | null>(null)

  const permissions = computed<string[]>(() => profile.value?.permissions ?? [])
  const superAdmin = computed<boolean>(() => !!profile.value?.super_admin)
  const nickname = computed<string>(() => profile.value?.nickname || profile.value?.username || '')

  /**
   * 是否必须先改密。
   *
   * 这不是"提示"而是"闸门"：后端 CheckLogin 会拦掉除改密外的全部接口，
   * 前端据此在登录后/刷新后直接把人送到个人中心，避免满屏 403。
   */
  const mustChangePassword = computed<boolean>(() => !!profile.value?.must_change_password)

  /** 只读角色：后端 CheckAuth 是最终闸门，前端据此提前隐藏写按钮，免得点了才 403 */
  const readOnly = computed<boolean>(() => !!profile.value?.read_only && !superAdmin.value)

  /**
   * 写动作段。后端按 HTTP 方法判定，前端只能按 slug 猜 —— 这份清单只影响**按钮显隐**，
   * 不是安全边界：漏掉一个最坏是点了收到 403，多列一个最坏是按钮被藏起来。
   */
  const WRITE_ACTIONS = new Set([
    'save', 'create', 'update', 'delete', 'add', 'remove', 'copy', 'import',
    'sync', 'run', 'execute', 'approve', 'reject', 'revoke', 'submit',
    'restore', 'force_delete', 'retry', 'enable', 'disable',
    'mark_read', 'mark_all_read', 'clear', 'rebuild', 'publish',
  ])

  function isWriteNode(node: string): boolean {
    const action = node.split(':').pop() ?? ''
    return WRITE_ACTIONS.has(action)
      || /^(batch_|force_|reset_|mark_|set_|revoke_|re_)[\w-]+$/.test(action)
  }

  function hasAuth(node: string | string[]): boolean {
    if (superAdmin.value) {
      return true
    }
    const nodes = Array.isArray(node) ? node : [node]
    return nodes.some((n) => permissions.value.includes(n) && !(readOnly.value && isWriteNode(n)))
  }

  /**
   * 该节点**或其任一子节点**有权限，只用于「能不能进这个页面」。
   *
   * 后端菜单接口按「有可见按钮 → 祖先菜单可见」下发，而 `meta.node` 存的是**菜单** slug。
   * 授权时通常只勾菜单下的按钮（菜单本身不单独勾），用精确匹配会把这些页面的访客挡在 403。
   *
   * 不放宽写权限：接口侧仍是精确 slug（后端 `CheckAuth` + `#[Permission]`），
   * 这里只决定「菜单入口是否可达」。
   */
  function hasAuthOrChild(node: string): boolean {
    if (superAdmin.value) {
      return true
    }
    if (permissions.value.includes(node)) {
      return true
    }
    const prefix = `${node}:`
    return permissions.value.some((p) => p.startsWith(prefix))
  }

  /**
   * 登录请求序号：并发登录时只认**最后一次发起**的结果。
   *
   * 两个登录请求同时在飞时，响应到达顺序与签发顺序无关。而后端对「同设备再次登录」
   * 会作废旧会话（旧令牌进黑名单），所以后到的响应如果恰好是**先签发**的那个，
   * `setToken` 就会把一个已被拉黑的令牌写进内存副本 —— 下一个请求立刻 401
   * 「登录状态已失效」，表现为「刚登录上就被踢回登录页」。
   */
  let loginSeq = 0

  async function login(params: LoginParams): Promise<void> {
    const seq = ++loginSeq
    const res = await loginApi(params)
    // 已被更新的一次登录（或登出）取代：丢弃这次结果，别把过期令牌写回去
    if (seq !== loginSeq) {
      return
    }

    setToken(res.token.token)
    token.value = res.token.token
    if (res.user) {
      profile.value = res.user as unknown as Profile
    }
  }

  async function fetchProfile(): Promise<Profile> {
    const p = await meApi()
    profile.value = p
    return p
  }

  /**
   * 只清本地登录态（不调后端）。
   *
   * 供「401 强制登出」与「主动登出」共用：两条路径必须做完全一样的清理，否则
   * 强制登出后内存里会残留上一个账号的 token 与 permissions（刷新前一直有效），
   * 表现为换账号登录后页面仍在按旧权限渲染。
   */
  function reset(): void {
    // 递增序号：在途的登录请求回来时会被判定为过期，不会把令牌写回去
    loginSeq++
    clearToken()
    token.value = ''
    profile.value = null
    // 允许下一次导航重新尝试 Cookie 会话恢复（新账号可能还有效）
    markSessionRestorePending()
  }

  async function logout(): Promise<void> {
    // 登出会清空登录态：在途的登录请求即使回来了也不能再把令牌写回去
    const seq = ++loginSeq

    try {
      await logoutApi()
    } catch {
      // 忽略登出接口异常
    }
    // 请求在飞时如果已经重新登录（或被别的清理接管），这里的收尾会把**新**令牌清掉，
    // 表现为「刚登录上就被踢回登录页」。序号变了就说明不该由这次登出收尾。
    if (seq !== loginSeq) {
      return
    }
    clearToken()
    token.value = ''
    profile.value = null
  }

  return {
    token,
    profile,
    permissions,
    superAdmin,
    nickname,
    mustChangePassword,
    readOnly,
    hasAuth,
    hasAuthOrChild,
    login,
    fetchProfile,
    logout,
    reset,
  }
})
