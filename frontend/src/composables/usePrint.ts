import { buildPrintDocument, type PrintDocumentOptions } from '@/utils/print'

/** 同一个页面只保留一个打印 iframe，重复调用直接复用（换内容前先清空） */
const FRAME_ID = 'art-print-frame'

export interface PrintElementOptions extends PrintDocumentOptions {
  /**
   * 打印前要从克隆内容里摘掉的元素（CSS 选择器）。
   *
   * 表格的工具栏、操作列常在内容区内部，没法用 `.no-print` 事先标；
   * 传 `['.art-table-toolbar', '.el-table__column--action']` 这类选择器更省事。
   */
  remove?: string[]
  /** 额外要一起克隆的节点（如挂在 body 上的浮层），默认只克隆目标元素自身 */
  extraNodes?: (string | HTMLElement)[]
}

/** 收集当前页面的样式表标签：克隆内容离不开它们，否则打印出来是无样式的裸 HTML */
function collectStyles(): string {
  const nodes = Array.from(document.querySelectorAll('style, link[rel="stylesheet"]'))
  return nodes.map((node) => node.outerHTML).join('\n')
}

/**
 * 打印元素（或选择器命中的第一个元素）。
 *
 * 实现要点：
 *  - 克隆到**独立 iframe** 再 `print()`，当前页面（含暗色主题、固定侧栏）完全不受影响；
 *  - 克隆的节点先摘掉 `remove` 命中的部分，避免把工具栏、操作列打进纸里；
 *  - 等 `load` 后再打：`document.write` 之后立刻 `print` 有概率丢掉外部 CSS，
 *    打出来是一版没有样式的表格（这个坑在慢一点的机器上才复现，很容易漏测）。
 *
 * @param target  CSS 选择器或元素本身
 * @param options 纸张方向、页边距、标题、要摘掉的节点
 */
export function printElement(target: string | HTMLElement, options: PrintElementOptions = {}): void {
  const source = typeof target === 'string' ? document.querySelector<HTMLElement>(target) : target
  if (!source) {
    return
  }

  const clone = source.cloneNode(true) as HTMLElement
  for (const selector of options.remove ?? []) {
    clone.querySelectorAll(selector).forEach((node) => node.remove())
  }

  // 额外节点拼在内容后面：报表常把「筛选条件」放在表格外的另一块区域
  let body = clone.outerHTML
  for (const extra of options.extraNodes ?? []) {
    const node = typeof extra === 'string' ? document.querySelector(extra) : extra
    if (node) {
      body += node.outerHTML
    }
  }

  const html = buildPrintDocument(body, collectStyles(), options)

  document.getElementById(FRAME_ID)?.remove()
  const frame = document.createElement('iframe')
  frame.id = FRAME_ID
  frame.setAttribute('aria-hidden', 'true')
  // 不能用 display:none —— 部分浏览器下隐藏的 iframe 打印出来是空白页
  frame.style.cssText = 'position:fixed;top:0;left:0;width:0;height:0;border:0;visibility:hidden'

  let printed = false
  const run = (): void => {
    if (printed) {
      return
    }
    printed = true
    frame.contentWindow?.focus()
    frame.contentWindow?.print()
    // print() 在多数浏览器是阻塞的，但 Chrome 系列可能立即返回：留一拍再移除，避免内容被清空
    window.setTimeout(() => frame.remove(), 1000)
  }

  frame.addEventListener('load', () => window.setTimeout(run, 50), { once: true })

  document.body.appendChild(frame)
  const doc = frame.contentDocument
  if (!doc) {
    frame.remove()
    return
  }
  doc.open()
  doc.write(html)
  doc.close()

  // 兜底：某些浏览器对 document.write 的内容不再触发 load
  window.setTimeout(run, 600)
}

/**
 * 打印的便捷入口。
 *
 * 组件里直接 `const { print } = usePrint()`，比到处 `import { printElement }` 顺手。
 */
export function usePrint() {
  return { print: printElement }
}
