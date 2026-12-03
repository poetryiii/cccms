/**
 * 列宽记忆：表头拖拽后按页面持久化（键 `cccms_table_width:<storageId>`）。
 *
 * 从 `ArtTable` 抽出来的原因：它就是「一份 map + 一次 localStorage 读写」的独立状态，
 * 与列显隐 / 排序草稿没有耦合，留在组件里只会让组件继续变长。
 */
import { ref, watch, type Ref } from 'vue'

const WIDTH_PREFIX = 'cccms_table_width:'

export interface ColumnWidthsApi {
  /** prop → 用户拖拽后的宽度（px）；没有记录的列仍走列定义里的 width */
  columnWidths: Ref<Record<string, number>>
  /** el-table 的 header-dragend：`column.property` 即列的 prop */
  onHeaderDragend: (newWidth: number, oldWidth: number, column: { property?: string }) => void
  /** 清空本页所有自定义列宽（列设置里的「重置列宽」） */
  resetWidths: () => void
}

/**
 * @param storageId 当前页面的存储标识（通常是 `storageKey || route.path`）
 * @param columns   列定义 getter：换成另一组列（切层级 / 切路由）时重新读一次
 */
export function useColumnWidths(storageId: () => string, columns: () => unknown): ColumnWidthsApi {
  const columnWidths = ref<Record<string, number>>({})

  function load(): Record<string, number> {
    try {
      const raw = localStorage.getItem(WIDTH_PREFIX + storageId())
      if (raw) {
        const parsed = JSON.parse(raw) as Record<string, number>
        return parsed && typeof parsed === 'object' ? parsed : {}
      }
    } catch {
      // 解析异常时回落为「无自定义列宽」
    }

    return {}
  }

  function persist(): void {
    try {
      localStorage.setItem(WIDTH_PREFIX + storageId(), JSON.stringify(columnWidths.value))
    } catch {
      // localStorage 不可用时忽略
    }
  }

  columnWidths.value = load()

  watch(columns, () => {
    columnWidths.value = load()
  })

  function onHeaderDragend(newWidth: number, _oldWidth: number, column: { property?: string }): void {
    const prop = column?.property
    if (!prop) {
      return
    }
    columnWidths.value = { ...columnWidths.value, [prop]: Math.round(newWidth) }
    persist()
  }

  function resetWidths(): void {
    columnWidths.value = {}
    persist()
  }

  return { columnWidths, onHeaderDragend, resetWidths }
}
