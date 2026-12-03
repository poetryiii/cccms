import { computed, type ComputedRef } from 'vue'
import { useMediaQuery } from '@vueuse/core'

/**
 * 全站断点（唯一来源）。
 *
 * 与 CSS 里的 `@media` 必须一一对应，改这里就要同步改样式，否则会出现
 * 「JS 认为已经是手机、样式还按桌面渲染」这种最难排查的错位：
 *   - `mobile`  ≤ 768px —— 手机竖屏：搜索区单列、抽屉从底部弹出、卡片列表
 *   - `tablet`  ≤ 900px —— 平板 / 竖屏笔电：侧栏变抽屉、内容区整页滚动、表格不固定高度
 *   - `desktop` > 900px —— 桌面：现状（表体内部滚动的密集布局）
 */
export const BREAKPOINT_MOBILE = 768
export const BREAKPOINT_TABLET = 900

export interface Breakpoint {
  /** ≤768px：手机竖屏 */
  isMobile: ComputedRef<boolean>
  /** ≤900px：需要「降级布局」的宽度（含平板） */
  isTablet: ComputedRef<boolean>
  /** >900px：桌面 */
  isDesktop: ComputedRef<boolean>
  /**
   * 主指针没有 hover 能力（触屏）。
   *
   * 用来兜住「只有 hover 才出现的操作入口」——手机上那些按钮永远不会出现，
   * 等于功能缺失。桌面带触摸屏的笔记本也会命中，多显示几个图标无害。
   */
  isTouch: ComputedRef<boolean>
  /**
   * 抽屉尺寸：手机上一律铺满（配合底部弹出），桌面上用传入的尺寸。
   *
   * `el-drawer` 的 `size` 在 `direction="btt"` 时表示**高度**，
   * 所以手机端返回的是高度百分比，桌面端返回的仍是宽度。
   */
  drawerSize: (desktop: number | string) => ComputedRef<string>
  /** 抽屉方向：手机从底部上滑（拇指可达），桌面从右侧滑出 */
  drawerDirection: ComputedRef<'rtl' | 'btt'>
  /** 弹窗宽度：手机上铺满（`el-dialog` 会再被 max-width 收一道，不会溢出） */
  dialogWidth: (desktop: string) => ComputedRef<string>
}

/**
 * 断点判断。
 *
 * 刻意**不**做成模块级单例：`useMediaQuery` 内部按作用域注册监听与清理，
 * 单例在 HMR / 多实例下容易残留监听；这里每次调用只是多几个 matchMedia 订阅，
 * 数量级可以忽略，换来的是组件卸载即自动清理。
 */
export function useBreakpoint(): Breakpoint {
  const isMobile = useMediaQuery(`(max-width: ${BREAKPOINT_MOBILE}px)`)
  const isTablet = useMediaQuery(`(max-width: ${BREAKPOINT_TABLET}px)`)
  const isTouch = useMediaQuery('(hover: none)')

  return {
    isMobile,
    isTablet,
    isDesktop: computed(() => !isTablet.value),
    isTouch,
    drawerSize: (desktop) =>
      computed(() => {
        if (!isMobile.value) {
          return typeof desktop === 'number' ? `${desktop}px` : desktop
        }
        // 底部抽屉占 85% 高度：留出顶部一条，用户能看见底下是被盖住的页面，
        // 也知道点遮罩可以关掉（全屏 100% 会让人以为进了新页面）
        return '85%'
      }),
    drawerDirection: computed(() => (isMobile.value ? 'btt' : 'rtl')),
    dialogWidth: (desktop) => computed(() => (isMobile.value ? '100%' : desktop)),
  }
}
