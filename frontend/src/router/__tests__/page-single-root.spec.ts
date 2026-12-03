import { describe, expect, it } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { parse } from '@vue/compiler-sfc'

/**
 * 回归护栏：layout 用 `<transition mode="out-in">` 包着 router-view，
 * 被它直接渲染的页面模板必须是**单根元素**。
 *
 * 顶层注释（或任何第二个节点）会让页面变成 Fragment：leave 阶段拿不到
 * 可动画的 DOM，out-in 就永远停在「离开中」，新页面不再挂载 ——
 * 表现极具迷惑性：点菜单后 URL 变了、内容区空白，F5 刷新却正常。
 * dev 构建会保留模板注释（prod 会剥离），所以这个坑只在开发时暴露，
 * 更要靠静态检查挡住。
 */
const PAGES_DIR = resolve(process.cwd(), 'src/pages')

/** 子组件目录里的多根是合法的，只有 router-view 直系的页面受约束 */
const SUB_COMPONENT_DIR = /[\\/](modules|parts|components|__tests__)[\\/]/

function pageFiles(dir: string): string[] {
  const out: string[] = []
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const full = join(dir, entry.name)
    if (entry.isDirectory()) {
      out.push(...pageFiles(full))
    } else if (entry.name.endsWith('.vue') && !SUB_COMPONENT_DIR.test(full)) {
      out.push(full)
    }
  }
  return out
}

/** 模板顶层节点：纯空白文本不算根，注释要算（dev 下会编译成 Comment vnode） */
function topLevelNodes(source: string) {
  const children = parse(source).descriptor.template?.ast?.children ?? []
  return children.filter(
    (node) => node.type !== 2 || Boolean(String((node as { content?: string }).content ?? '').trim()),
  )
}

describe('路由页面模板单根约束', () => {
  it('顶层只有一个元素节点（不能有注释或第二个根节点）', () => {
    const violations: string[] = []
    for (const file of pageFiles(PAGES_DIR)) {
      const roots = topLevelNodes(readFileSync(file, 'utf8'))
      if (roots.length !== 1 || Number(roots[0].type) !== 1) {
        violations.push(file.slice(PAGES_DIR.length).replace(/\\/g, '/'))
      }
    }
    expect(violations).toEqual([])
  })

  it('护栏自身有效：顶层注释会被识别为多根', () => {
    const roots = topLevelNodes('<template>\n  <!-- 说明 -->\n  <div />\n</template>')
    expect(roots).toHaveLength(2)
    expect(Number(roots[0].type)).toBe(3)
  })
})
