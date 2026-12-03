#!/usr/bin/env node
/**
 * 生成图标字体子集（`npm run icons:build`，由 `predev` / `prebuild` 自动触发）。
 *
 * 背景：`remixicon` 全量 3229 个字形，woff2 有 185 KB，全站实际只用 70 来个。
 * 而 `remixicon/fonts/remixicon.css` 还会把 eot / ttf / woff / **3 MB 的 svg** 一起带进 dist
 * （浏览器只会下 woff2，但发布包里得白扛这些文件）。
 *
 * 做法：只保留「源码真的用到」的字形，产出
 *   - `src/assets/fonts/remixicon-subset.woff2`  子集字体（约几 KB）
 *   - `src/assets/fonts/remixicon-subset.json`   子集清单，供 `icons:report` 查过期
 *   - `src/assets/styles/remixicon-subset.css`   自己的 @font-face + 基础类 + 用到的图标规则
 *
 * 图标清单与 `icons:report` 共用 `icon-scan.mjs`：两边各扫一遍迟早会漏，
 * 漏掉的表现就是界面上一个空白方块，很难发现。
 *
 * 这三个产物是**构建产物**：改了图标就跑一次（`predev` / `prebuild` 已自动跑）。
 */
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import subsetFont from 'subset-font'
import { REMIX_FONT_DIR, SRC, loadIconRules, readRemixCss, scanUsage } from './icon-scan.mjs'

const OUT_FONT_DIR = join(SRC, 'assets/fonts')
const OUT_FONT = join(OUT_FONT_DIR, 'remixicon-subset.woff2')
const OUT_MANIFEST = join(OUT_FONT_DIR, 'remixicon-subset.json')
const OUT_CSS = join(SRC, 'assets/styles/remixicon-subset.css')
/**
 * 全量字体 + 全量图标名清单：给「图标选择器」和「数据库里配了子集外图标」兜底用。
 *
 * 它们**不进首屏**：字体由 `utils/iconFont.ts` 在真正需要时用 FontFace 拉一次，
 * 清单由选择器打开时 fetch —— 所以都只是躺在 dist 里的静态资源，
 * 不会撑大主包（清单 3200 多个名字塞进 JS 大约要 12 KB gzip）。
 */
const OUT_FULL = join(OUT_FONT_DIR, 'remixicon-full.woff2')
const OUT_CATALOG = join(SRC, 'assets/icons/remixicon-catalog.json')

const SIZE_WARN_KB = 60

async function main() {
  const css = readRemixCss()
  const { utilities, rules } = loadIconRules(css)
  const { used } = scanUsage()

  const names = [...used.keys()].sort()
  const missing = names.filter((name) => !rules.has(name))
  if (missing.length > 0) {
    // 与 icons:report 同一套判据：名字不存在就没法进字体，硬生成只会得到空白方块
    console.error(`[图标子集] 以下图标在 remixicon 里不存在，先修名字：\n  ${missing.join(', ')}`)
    process.exit(1)
  }

  if (names.length === 0) {
    console.error('[图标子集] 没扫到任何图标名，拒绝生成空字体（先检查 scripts/icon-scan.mjs）')
    process.exit(1)
  }

  const codepoints = names.map((name) => parseInt(rules.get(name).hex, 16))
  const text = String.fromCodePoint(...codepoints)
  const source = readFileSync(join(REMIX_FONT_DIR, 'remixicon.woff2'))
  const subset = await subsetFont(source, text, { targetFormat: 'woff2' })

  const header = [
    '/*',
    ' * 本文件由 `npm run icons:build` 生成，请勿手改。',
    ' * 图标清单来自 scripts/icon-scan.mjs（与 npm run icons:report 同源）。',
    ` * 当前子集：${names.length} 个字形，${(subset.length / 1024).toFixed(1)} KB。`,
    ' */',
  ].join('\n')

  const fontFace = [
    '@font-face {',
    "  font-family: 'remixicon';",
    "  src: url('../fonts/remixicon-subset.woff2') format('woff2');",
    '  font-display: swap;',
    '  font-style: normal;',
    '  font-weight: normal;',
    '}',
  ].join('\n')

  const iconRules = names.map((name) => rules.get(name).rule).join('\n')

  /**
   * 全量字体加载完成后挂到 `<html>` 上，图标统一切到全量族（它是子集的超集）。
   *
   * 用属性/类切换而不是逐个图标判断，是因为一旦切过去就没有理由再切回来 ——
   * 反过来说，**没有这个类时全量字体一个字节都不会下载**（没有 @font-face 声明，也没有引用）。
   */
  const fullFontSwitch = [
    '/* 全量字体按需加载完成后由 utils/iconFont.ts 挂上 .icon-font-full */',
    "html.icon-font-full [class^='ri-'],",
    "html.icon-font-full [class*=' ri-'] {",
    "  font-family: 'remixicon-full' !important;",
    '}',
  ].join('\n')

  mkdirSync(OUT_FONT_DIR, { recursive: true })
  mkdirSync(join(SRC, 'assets/icons'), { recursive: true })
  mkdirSync(join(SRC, 'assets/styles'), { recursive: true })
  writeFileSync(OUT_FONT, subset)
  writeFileSync(OUT_MANIFEST, `${JSON.stringify(names, null, 2)}\n`)
  writeFileSync(OUT_CSS, `${header}\n${fontFace}\n\n${utilities}\n\n${iconRules}\n${fullFontSwitch}\n`)

  // 全量字体：不在首屏加载，等 `ensureFullIconFont()` 真的要用时才拉
  copyFileSync(join(REMIX_FONT_DIR, 'remixicon.woff2'), OUT_FULL)
  writeFileSync(OUT_CATALOG, `${JSON.stringify([...rules.keys()].sort())}\n`)

  const kb = subset.length / 1024
  console.log(
    `[图标子集] ${names.length} 个字形 → ${kb.toFixed(1)} KB woff2` +
      `（全量备用 ${(source.length / 1024).toFixed(0)} KB / ${rules.size} 个图标，按需加载）`,
  )

  if (kb > SIZE_WARN_KB) {
    console.warn(`[图标子集] 体积异常（> ${SIZE_WARN_KB} KB）：用量统计可能退化成全量，检查 scripts/icon-scan.mjs`)
  }
}

await main()
