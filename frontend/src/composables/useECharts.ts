import { nextTick, onActivated, onBeforeUnmount, onMounted, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { echarts } from '@/utils/echarts'
import { useSettingStore } from '@/stores/setting'

type ChartInstance = ReturnType<typeof echarts.init>

/** 页面交给 echarts 的 option（配合 notMerge 使用，每次都要给完整配置） */
export type ChartOption = Parameters<ChartInstance['setOption']>[0]

export interface ChartSource {
  /** 容器 ref；用 `v-if` 控制显隐的页面在渲染时会重新 init */
  el: Ref<HTMLElement | undefined>
  /** 构建完整 option；返回 null 表示「数据还没到，先别画」 */
  build: (ctx: { dark: boolean; locale: string }) => ChartOption | null
}

/**
 * 图表生命周期统一封装（工作台 / 接口监控 / 操作日志三页共用）。
 *
 * 解决三件原先各写一遍的事：
 *  1. **尺寸**：用 `ResizeObserver` 监听容器，而不只是 window.resize —— 侧栏折叠 / 展开会改变
 *     内容区宽度但**不触发** window.resize，只监听窗口的话图表会一直按旧宽度画（错位/留白）。
 *     接口监控页原先甚至连 window.resize 都没监听。
 *  2. **主题与语言**：echarts 是命令式渲染，`isDark` / `locale` 变化后必须整体重绘；
 *     `setOption(option, true)`（notMerge）保证 series 颜色、图例顺序不会残留上一次的配置。
 *  3. **销毁**：keep-alive 页面反复进出时只 init 一次，卸载时观察器与实例都要释放。
 *
 * 页面用法：
 * ```ts
 * const { renderAll } = useECharts({
 *   trend: { el: trendRef, build: () => (stats.value ? {...} : null) },
 * })
 * // 数据到达后 renderAll() 即可；主题/语言/尺寸由封装自己处理
 * ```
 */
export function useECharts(sources: Record<string, ChartSource>) {
  const setting = useSettingStore()
  const { locale } = useI18n({ useScope: 'global' })

  const instances = new Map<string, ChartInstance>()
  const observers = new Map<string, ResizeObserver>()
  let frame = 0

  function context(): { dark: boolean; locale: string } {
    return { dark: setting.isDark, locale: locale.value }
  }

  /** 取（必要时创建）实例 */
  function ensure(key: string): ChartInstance | null {
    const source = sources[key]
    const el = source?.el.value
    if (!source || !el) {
      return null
    }
    const existing = instances.get(key)
    if (existing && !existing.isDisposed()) {
      return existing
    }
    const chart = echarts.init(el)
    instances.set(key, chart)

    const observer = new ResizeObserver(() => scheduleResize())
    observer.observe(el)
    observers.set(key, observer)
    return chart
  }

  /** 容器尺寸变化可能连续触发（拖拽侧栏），用 rAF 合并成一次 resize */
  function scheduleResize(): void {
    if (frame) {
      return
    }
    frame = requestAnimationFrame(() => {
      frame = 0
      resizeAll()
    })
  }

  function resizeAll(): void {
    for (const chart of instances.values()) {
      if (!chart.isDisposed()) {
        // 关掉动画：尺寸变化时补间会让柱子/折线「抖一下」
        chart.resize({ animation: { duration: 0 } })
      }
    }
  }

  function renderAll(): void {
    const ctx = context()
    for (const key of Object.keys(sources)) {
      const chart = ensure(key)
      if (!chart) {
        continue
      }
      const option = sources[key].build(ctx)
      if (option) {
        chart.setOption(option, true)
      }
    }
  }

  onMounted(() => {
    renderAll()
  })

  // keep-alive 缓存后重新进入：容器尺寸可能已变（窗口在别的标签页里被缩放过）
  onActivated(() => {
    void nextTick(() => {
      renderAll()
      resizeAll()
    })
  })

  watch([() => setting.isDark, locale], () => {
    void nextTick(() => renderAll())
  })

  onBeforeUnmount(() => {
    if (frame) {
      cancelAnimationFrame(frame)
      frame = 0
    }
    for (const observer of observers.values()) {
      observer.disconnect()
    }
    observers.clear()
    for (const chart of instances.values()) {
      if (!chart.isDisposed()) {
        chart.dispose()
      }
    }
    instances.clear()
  })

  return { renderAll, resizeAll }
}
