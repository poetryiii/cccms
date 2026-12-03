import fs from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'
import { CONFIG_LABEL_WIDTH, FORM_LABEL_WIDTH } from '../form'

/**
 * 表单标签宽度的护栏。
 *
 * 起因：同一个后台里 `label-width` 散成了 11 种取值（60/80/88/90/92/96/104/110/130/140/260），
 * 都是**字面量**，靠肉眼发现不了、靠 grep 才数得清。归并成常量后，这里把「不许再写字面量」
 * 变成可执行的约束 —— 否则下一个页面随手写个 `98px`，一年后又是 12 种。
 *
 * 为什么放在 vitest 里而不是构建前的脚本：它断言的是源码约定，跟 `check-menu.mjs`
 * 那种「与运行时数据比对」的任务不同；`npm test` 已经是 CI 的必经环节，不必再加一个入口。
 */

/**
 * 源码根目录。
 *
 * 不用 `import.meta.url` + `fileURLToPath`：vitest（jsdom 环境）里模块 URL 是
 * `http://localhost/...`，`fileURLToPath` 会抛 "The URL must be of scheme file"。
 * vitest 的 cwd 就是 `frontend/`（见 `vitest.config.ts`），拼 `src` 即可。
 */
const SRC_DIR = path.resolve(process.cwd(), 'src')

/** 注释行：文档与 CSS 里会引用历史取值，不能被当成真实用法 */
const COMMENT_LINE = /^\s*(\*|\/\/|<!--|\/\*)/

/** 真实用法：`label-width="96px"`（带 `:` 前缀的绑定已经是常量，不会命中） */
const LITERAL = /(?<!:)\blabel-width="(\d+px)"/g

const ALLOWED = new Set<string>([
  ...Object.values(FORM_LABEL_WIDTH),
  CONFIG_LABEL_WIDTH,
])

function vueFiles(dir: string, out: string[] = []): string[] {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name)
    if (entry.isDirectory()) {
      if (entry.name !== '__tests__' && entry.name !== 'node_modules') vueFiles(full, out)
    } else if (entry.name.endsWith('.vue')) {
      out.push(full)
    }
  }
  return out
}

describe('表单标签宽度', () => {
  it('三档取值互不相同，且都不小于归并前的最小值', () => {
    const values = Object.values(FORM_LABEL_WIDTH).map((v) => Number.parseInt(v, 10))

    expect(new Set(values).size).toBe(values.length)
    // 归并只放大不缩小：标签区变宽不会把输入框挤窄，也不会让标签换行
    expect(Math.min(...values)).toBeGreaterThanOrEqual(96)
    expect(Number.parseInt(CONFIG_LABEL_WIDTH, 10)).toBeGreaterThan(Math.max(...values))
  })

  it('页面与组件里不许出现 label-width 字面量（注释除外）', () => {
    const offenders: string[] = []

    for (const file of vueFiles(SRC_DIR)) {
      const lines = fs.readFileSync(file, 'utf8').split(/\r?\n/)

      lines.forEach((line, index) => {
        if (COMMENT_LINE.test(line)) return
        for (const match of line.matchAll(LITERAL)) {
          offenders.push(`${path.relative(SRC_DIR, file)}:${index + 1} → label-width="${match[1]}"`)
        }
      })
    }

    expect(offenders).toEqual([])
  })

  it('所有取值都来自允许集合（防止绕过常量直接写别的 px）', () => {
    const values = new Set<string>(Object.values(FORM_LABEL_WIDTH))
    values.add(CONFIG_LABEL_WIDTH)

    expect([...values].every((value) => ALLOWED.has(value))).toBe(true)
    expect([...ALLOWED].every((value) => /^\d+px$/.test(value))).toBe(true)
  })
})
