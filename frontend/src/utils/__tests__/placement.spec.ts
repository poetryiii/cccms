import { describe, expect, it } from 'vitest'
import { clampToViewport } from '@/utils/placement'

/** 常见的 1440×900 视口 */
const VIEWPORT = { width: 1440, height: 900 }
/** 一个 180×120 的右键菜单 */
const MENU = { width: 180, height: 120 }

describe('浮层贴边限制（右键菜单）', () => {
  it('视口内原样返回，不做任何偏移', () => {
    expect(clampToViewport({ x: 300, y: 200 }, MENU, VIEWPORT)).toEqual({ x: 300, y: 200 })
  })

  it('右 / 下超界时往回挪，并保留 8px 边距', () => {
    // 点在最右下角：菜单要整体挪到视口内
    expect(clampToViewport({ x: 1440, y: 900 }, MENU, VIEWPORT)).toEqual({
      x: 1440 - 180 - 8,
      y: 900 - 120 - 8,
    })
  })

  it('只在一个方向超界时，另一个方向保持鼠标位置', () => {
    expect(clampToViewport({ x: 1430, y: 200 }, MENU, VIEWPORT)).toEqual({ x: 1440 - 180 - 8, y: 200 })
    expect(clampToViewport({ x: 300, y: 880 }, MENU, VIEWPORT)).toEqual({ x: 300, y: 900 - 120 - 8 })
  })

  it('坐标落进负值（例如从浏览器外拖进来）时收到边距上', () => {
    expect(clampToViewport({ x: -40, y: -10 }, MENU, VIEWPORT)).toEqual({ x: 8, y: 8 })
  })

  it('浮层比视口还大时贴左上角，溢出交给内部滚动', () => {
    const huge = { width: 2000, height: 1200 }
    expect(clampToViewport({ x: 500, y: 300 }, huge, VIEWPORT)).toEqual({ x: 8, y: 8 })
  })

  it('边距可配置：卡片式浮层希望离边远一点', () => {
    expect(clampToViewport({ x: 1440, y: 900 }, MENU, VIEWPORT, 24)).toEqual({
      x: 1440 - 180 - 24,
      y: 900 - 120 - 24,
    })
  })
})
