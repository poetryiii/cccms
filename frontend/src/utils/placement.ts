/**
 * 浮层定位的纯计算（不碰 DOM，便于单测）。
 *
 * 目前只有右键菜单在用：它跟着鼠标坐标弹，靠近右/下边缘时会超出视口，
 * 用户看到的是半个菜单 + 需要滚动的页面。这类「算错了要等肉眼发现」的活
 * 抽成纯函数比塞在组件里靠手点靠谱。
 */

export interface Point {
  x: number
  y: number
}

export interface Size {
  width: number
  height: number
}

/**
 * 把浮层左上角限制在视口内。
 *
 * 与 popper 的 flip 不同：右键菜单只能**平移**（不能翻到鼠标左上方，那会和用户
 * 的心智不符），所以只做 clamp —— 右下超界就往回挪，四周至少留 `gap`。
 *
 * 边界情况：浮层比视口还大时，`viewport - size - gap` 会小于 `gap`，
 * 最终落在 `gap`（贴左上角），溢出部分由浮层自己的 `max-height` + 滚动兜底。
 *
 * @param point    期望位置（通常是鼠标坐标）
 * @param size     浮层实际尺寸（渲染后量出来的）
 * @param viewport 视口尺寸（`window.innerWidth/innerHeight`）
 * @param gap      与视口边缘的最小间距
 */
export function clampToViewport(point: Point, size: Size, viewport: Size, gap = 8): Point {
  return {
    x: Math.max(gap, Math.min(point.x, viewport.width - size.width - gap)),
    y: Math.max(gap, Math.min(point.y, viewport.height - size.height - gap)),
  }
}
