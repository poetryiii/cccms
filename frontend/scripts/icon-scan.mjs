/**
 * 图标扫描的共用内核（`icon-usage.mjs` 与 `build-icon-font.mjs` 都用它）。
 *
 * 为什么抽出来：字体子集化必须与「用量统计」拿到**完全一致**的图标清单 ——
 * 两边各扫一遍，早晚会有一边漏掉一个名字，表现就是界面上出现空白方块。
 * 所以「源码里用了哪些图标」「字体里有哪些图标」这两件事只在这里实现一次。
 */
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs'
import { extname, join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

/** frontend/ 目录（脚本都在 frontend/scripts/ 下） */
export const ROOT = fileURLToPath(new URL('..', import.meta.url))
export const SRC = join(ROOT, 'src')
/** remixicon 的类名表（同时也决定了每个图标的码位） */
export const REMIX_CSS = join(ROOT, 'node_modules/remixicon/fonts/remixicon.css')
export const REMIX_FONT_DIR = join(ROOT, 'node_modules/remixicon/fonts')
export const ICON_TS = join(SRC, 'utils/icon.ts')

/**
 * 源码里出现的任意 `ri-xxx` 类名。
 *
 * 早先只匹配 `ri-xxx-line` / `ri-xxx-fill`，结果 remixicon 里另一类**单风格图标**
 * （没有 fill/line 成对后缀，如 `ri-translate-2` / `ri-line-height` / `ri-draggable`）
 * 永远进不了子集字体 —— 界面上就是空白方块，而 `icons:report` 也查不出来
 * （它们压根没被扫到，自然不算「拼错」）。
 */
const RI_PATTERN = /\bri-[a-z0-9-]*[a-z0-9]\b/g
/** remixicon.css 里的尺寸工具类，长得像图标名但不是（`ri-fw` / `ri-2x` / …） */
const RI_UTILITY = /^ri-(?:lg|xl|xxs|xs|sm|fw)$|^ri-\d+x$/
/** `utils/icon.ts` 里的映射对：'icon-user': 'ri-user-3-line' */
const MAP_PATTERN = /['"`](icon-[a-z0-9-]+)['"`]\s*:\s*['"`](ri-[a-z0-9-]+)['"`]/g
/** remixicon.css 里的单条图标规则：`.ri-add-line:before { content: "\ea13"; }` */
const RULE_PATTERN = /^\.(ri-[a-z0-9-]+):before\s*\{\s*content:\s*"\\([0-9a-fA-F]+)"\s*;?\s*\}/gm
const SKIP_DIRS = new Set(['node_modules', 'dist', '.git'])

/**
 * 去掉不参与渲染的部分：`<style>` 块（里面的 `.icon-picker` 是 CSS 类名）、
 * 注释（JSDoc 里 `ri-xxx-line` 是占位写法）。
 * 不去掉的话，类名会被当成图标名统计，噪音比信号还大。
 */
export function stripNoise(text) {
  return text
    .replace(/<style[\s\S]*?<\/style>/g, '')
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/^\s*\/\/.*$/gm, '')
}

/** `ri-xxx-line` / `icon-xxx` 这类占位名不是真实图标，统一忽略 */
export const isPlaceholder = (name) => /x{2,}/.test(name)

/** 递归收集源码文件（只要会渲染图标的类型） */
function walk(dir, out = []) {
  for (const entry of readdirSync(dir)) {
    if (SKIP_DIRS.has(entry)) {
      continue
    }
    const full = join(dir, entry)
    if (statSync(full).isDirectory()) {
      walk(full, out)
    } else if (['.vue', '.ts', '.js'].includes(extname(entry))) {
      out.push(full)
    }
  }
  return out
}

function assertCss() {
  if (!existsSync(REMIX_CSS)) {
    console.error(`[图标] 找不到 ${relative(ROOT, REMIX_CSS)}，请先 npm install`)
    process.exit(1)
  }
}

/** remixicon.css 的全文（生成子集 CSS 时需要原样搬走基础类） */
export function readRemixCss() {
  assertCss()
  return readFileSync(REMIX_CSS, 'utf8')
}

/**
 * 拆开 remixicon.css：`@font-face` 之后、第一条图标规则之前是基础类
 * （`[class^="ri-"]` 的字体声明与 `.ri-lg` / `.ri-fw` 这类尺寸工具类）。
 *
 * 返回值里 `utilities` 是那段原文，`rules` 是「图标名 → 码位 + 原始规则文本」。
 */
export function loadIconRules(css = readRemixCss()) {
  const rules = new Map()
  let firstRuleIndex = -1
  for (const match of css.matchAll(RULE_PATTERN)) {
    rules.set(match[1], { hex: match[2], rule: match[0].replace(/\s+/g, ' ').trim() })
    if (firstRuleIndex < 0) {
      firstRuleIndex = match.index
    }
  }

  // 基础类的起点：`@font-face { ... }` 闭合之后
  const fontFaceEnd = css.indexOf('}', css.indexOf('@font-face'))
  const utilities = css
    .slice(fontFaceEnd + 1, firstRuleIndex < 0 ? undefined : firstRuleIndex)
    .trim()

  return { utilities, rules }
}

/** 字体里真实存在的图标名 */
export function loadFontIcons(css = readRemixCss()) {
  return new Set(loadIconRules(css).rules.keys())
}

/** 字体文件体积（woff2 / woff / ttf / eot） */
export function loadFontSizes() {
  const result = []
  for (const name of readdirSync(REMIX_FONT_DIR)) {
    if (!/\.(woff2|woff|ttf|eot)$/.test(name)) {
      continue
    }
    result.push({ name, bytes: statSync(join(REMIX_FONT_DIR, name)).size })
  }
  return result.sort((a, b) => b.bytes - a.bytes)
}

/**
 * 扫源码，得出「实际用到的图标」。
 *
 * `used` 含两类来源：模板/脚本里直接写的 `ri-xxx-line`，以及 `utils/icon.ts`
 * 映射表右侧的值（菜单下发的是 `icon-xxx` 别名，真正渲染的是映射后的 `ri-xxx`）。
 */
export function scanUsage() {
  const used = new Map() // ri 名 → 出现次数
  const perFile = new Map() // 文件 → 用到的 ri 名集合

  const files = walk(SRC)
  const texts = new Map(files.map((file) => [file, stripNoise(readFileSync(file, 'utf8'))]))

  for (const file of files) {
    const hits = texts.get(file).match(RI_PATTERN)
    if (!hits) {
      continue
    }
    const set = new Set()
    for (const hit of hits) {
      if (isPlaceholder(hit) || RI_UTILITY.test(hit)) {
        continue
      }
      used.set(hit, (used.get(hit) ?? 0) + 1)
      set.add(hit)
    }
    if (set.size > 0) {
      perFile.set(relative(ROOT, file).replace(/\\/g, '/'), set)
    }
  }

  const mapPairs = []
  const mapKeys = new Set()
  if (existsSync(ICON_TS)) {
    const text = stripNoise(readFileSync(ICON_TS, 'utf8'))
    for (const match of text.matchAll(MAP_PATTERN)) {
      mapPairs.push({ alias: match[1], icon: match[2] })
      mapKeys.add(match[1])
      if (!isPlaceholder(match[2])) {
        used.set(match[2], (used.get(match[2]) ?? 0) + 1)
      }
    }
  }

  // 源码里出现的 `icon-xxx` 别名（菜单/配置里下发的那种）
  const aliasPattern = /\bicon-[a-z0-9-]+\b/g
  const usedAliases = new Set()
  for (const text of texts.values()) {
    // 别名只可能出现在字符串值里（name="icon-user" / icon: 'icon-user'）；
    // class="icon-picker-grid" 这类是样式类名，必须先摘掉，否则全是噪音
    const valuesOnly = text.replace(/\s(?:class|:class|style)="[^"]*"/g, ' ')
    for (const hit of valuesOnly.matchAll(aliasPattern)) {
      if (!isPlaceholder(hit[0])) {
        usedAliases.add(hit[0])
      }
    }
  }

  return { used, perFile, mapPairs, mapKeys, usedAliases }
}
