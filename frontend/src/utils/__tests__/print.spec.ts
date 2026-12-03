import { describe, expect, it } from 'vitest'
import { buildPrintDocument, escapeHtml } from '@/utils/print'

describe('打印文档拼装', () => {
  it('默认 A4 纵向、12mm 页边距', () => {
    const html = buildPrintDocument('<p>hi</p>')
    expect(html).toContain('size: A4 portrait')
    expect(html).toContain('margin: 12mm')
  })

  it('横向与自定义页边距', () => {
    const html = buildPrintDocument('<p>hi</p>', '', { horizontal: true, margin: '5mm 8mm' })
    expect(html).toContain('size: A4 landscape')
    expect(html).toContain('margin: 5mm 8mm')
  })

  it('样式表串与正文都被带上', () => {
    const html = buildPrintDocument('<table></table>', '<style>.a{color:red}</style>')
    expect(html).toContain('<style>.a{color:red}</style>')
    expect(html).toContain('<body><table></table></body>')
  })

  it('标题里的尖括号被转义，不会破坏文档结构', () => {
    const html = buildPrintDocument('', '', { title: '<script>x</script>' })
    expect(html).toContain('<title>&lt;script&gt;x&lt;/script&gt;</title>')
    expect(html).not.toContain('<script>x</script>')
  })

  it('附加 CSS 拼在基础样式之后（便于覆盖分页规则）', () => {
    const html = buildPrintDocument('', '', { extraCss: '.page-break{page-break-after:always}' })
    expect(html.indexOf('.page-break')).toBeGreaterThan(html.indexOf('print-color-adjust'))
  })

  it('内置「打印时隐藏」约定：.no-print 与 [data-print=hide]', () => {
    const html = buildPrintDocument('')
    expect(html).toContain('.no-print')
    expect(html).toContain('[data-print="hide"]')
  })
})

describe('escapeHtml', () => {
  it('五个特殊字符全部转义', () => {
    expect(escapeHtml(`<a href="x">&'</a>`)).toBe('&lt;a href=&quot;x&quot;&gt;&amp;&#39;&lt;/a&gt;')
  })

  it('普通文本原样返回', () => {
    expect(escapeHtml('销售日报 2026-11')).toBe('销售日报 2026-11')
  })
})
