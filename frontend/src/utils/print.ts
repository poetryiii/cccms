/**
 * 打印文档的拼装（纯函数，便于单测；真正调 `window.print()` 的在 `composables/usePrint.ts`）。
 *
 * 为什么不用 `window.print()` 直接打当前页：
 *  - 页面里全是侧栏、页签、工具栏、固定定位元素，逐个 `@media print { display:none }`
 *    要改一堆全局样式，还会和暗色主题打架；
 *  - 用独立 iframe 打「克隆出来的内容」时，当前页面不受影响，打印完关掉即可。
 */

export interface PrintDocumentOptions {
  /** 打印标题（浏览器页眉/另存为 PDF 时的文件名） */
  title?: string
  /** 横向（默认纵向） */
  horizontal?: boolean
  /** 页边距，默认 `12mm` */
  margin?: string
  /** 追加的 CSS（分页控制、缩放等），原样拼在基础样式之后 */
  extraCss?: string
}

/** 标题可能来自用户输入（如报表名），必须转义，否则一个 `<` 就把文档结构破坏了 */
export function escapeHtml(text: string): string {
  return text.replace(/[&<>"']/g, (ch) => {
    switch (ch) {
      case '&':
        return '&amp;'
      case '<':
        return '&lt;'
      case '>':
        return '&gt;'
      case '"':
        return '&quot;'
      default:
        return '&#39;'
    }
  })
}

/**
 * 拼出可直接写进 iframe 的完整 HTML。
 *
 * @param body   要打印的内容（已序列化的 HTML）
 * @param styles 当前页面收集到的 `<style>` / `<link rel="stylesheet">` 标签串
 * @param options 页面尺寸与附加样式
 */
export function buildPrintDocument(body: string, styles = '', options: PrintDocumentOptions = {}): string {
  const { title = '', horizontal = false, margin = '12mm', extraCss = '' } = options
  const page = `@page { size: A4 ${horizontal ? 'landscape' : 'portrait'}; margin: ${margin}; }`

  return `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<title>${escapeHtml(title)}</title>
<style>
${page}
html, body { margin: 0; padding: 0; background: #fff; color: #1f2329; }
/* 保留背景色/斑马纹：默认会被浏览器在省墨模式下丢掉 */
* { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.no-print, [data-print="hide"] { display: none !important; }
${extraCss}
</style>
${styles}
</head>
<body>${body}</body>
</html>`
}
