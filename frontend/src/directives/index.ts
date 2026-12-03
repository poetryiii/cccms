import { effectScope, watchEffect, type App, type DirectiveBinding, type EffectScope } from 'vue'
import { useUserStore } from '@/stores/user'
import { enqueueTrack } from '@/api/track'

/** 每个元素一个 effect 作用域：绑定值或权限变化时重算，卸载时销毁 */
const scopes = new WeakMap<HTMLElement, EffectScope>()

/** `v-track` 绑定的点击回调（卸载时必须解绑，否则 el-button 复用同一节点会重复计数） */
const trackHandlers = new WeakMap<HTMLElement, () => void>()

/**
 * 关键按钮埋点：`v-track="'user.create'"`，也可传对象 `{ target, event }`。
 *
 * 为什么用指令而不是在每个 `@click` 里手写 `track()`：
 *   - 漏写不会报错，只会让统计悄悄失真；指令挂在模板上，Review 时一眼能看出「这个按钮有埋点」；
 *   - 不侵入业务回调：点击处理函数仍只关心业务，埋点失败（未登录 / 队列满）也不影响它。
 *
 * 只统计**点击**，不统计「成功」：是否成功由服务端 `sys_log` 的 status 回答，
 * 前端在这里再判一次只会得到两份互相矛盾的数字。
 */
type TrackBinding = string | { target: string; event?: string }

function trackDirective(el: HTMLElement, binding: DirectiveBinding<TrackBinding | undefined>): void {
  const previous = trackHandlers.get(el)
  if (previous) {
    el.removeEventListener('click', previous)
    trackHandlers.delete(el)
  }

  const value = binding.value
  if (!value) {
    return
  }

  const target = typeof value === 'string' ? value : value.target
  const event = typeof value === 'string' ? 'button_click' : (value.event ?? 'button_click')
  if (!target) {
    return
  }

  const handler = (): void => {
    enqueueTrack({ event, target, path: window.location.hash.replace(/^#/, '').split('?')[0] })
  }
  el.addEventListener('click', handler)
  trackHandlers.set(el, handler)
}

/**
 * 按钮级权限指令：`v-auth="'cccms:user:save'"`，也支持数组（命中任一即通过）。
 *
 * 用 `display: none` 而不是移除 DOM：元素仍在，权限变化后可恢复，
 * 也避免 Vue 在 patch 时找不到自己创建过的节点。
 *
 * 只能挂在「根节点是单个元素」的组件上（如 el-button / el-dropdown / el-upload）。
 * 多根节点组件（如 el-dropdown-item，内部是 ElRovingFocusItem）挂不上，
 * Vue 会告警且隐藏失效，这类场景请改用 `v-if="hasAuth('...')"`。
 */
function authDirective(el: HTMLElement, binding: DirectiveBinding<string | string[] | undefined>): void {
  // 绑定值可能被改写，重建前先销毁上一次的 effect，避免多个 watchEffect 争抢同一个元素
  scopes.get(el)?.stop()

  const user = useUserStore()
  const scope = effectScope()
  scopes.set(el, scope)

  // 用 watchEffect 而不是一次性求值：权限集合变化（后台改权限后刷新 profile / 切换账号）
  // 时组件不一定重新渲染，只靠 mounted + updated 会让按钮停留在旧状态
  scope.run(() => {
    watchEffect(() => {
      const pass = !binding.value || user.hasAuth(binding.value)
      el.style.display = pass ? '' : 'none'
    })
  })
}

export function setupDirectives(app: App): void {
  app.directive('auth', {
    mounted: authDirective,
    updated: authDirective,
    unmounted(el: HTMLElement) {
      scopes.get(el)?.stop()
      scopes.delete(el)
    },
  })

  app.directive('track', {
    mounted: trackDirective,
    updated: trackDirective,
    unmounted(el: HTMLElement) {
      const handler = trackHandlers.get(el)
      if (handler) {
        el.removeEventListener('click', handler)
        trackHandlers.delete(el)
      }
    },
  })
}
