/**
 * 界面文案长度体检（CI 用）。
 *
 * 规则：中文界面文案**单条不超过 24 字**（含占位符 `{xxx}` 的字符数，按 `Array.from` 计，
 * 一个 emoji / 全角符号都算 1 字）。超长文案在表格列、按钮、toast 里会换行或截断，
 * 而这类问题只有真正渲染到那条文案时才看得出来，所以放到脚本里拦。
 *
 * 覆盖两处：
 *  ① `src/locales/zh-CN/**`（前端语言包，TS 模块，按「目录路径 = 命名空间」拍平）
 *  ② `../server/plugin/<plugin>/lang/zh-CN/*.php`（后端返回给界面的提示语，`--server` 时一起查）
 *
 * 例外（`ALLOW`）：占位符本身就把字数占满、再压只能丢掉字段的消息。
 * 每条都必须写清理由，**新增例外要谨慎** —— 例外越多，这条规则越没有意义。
 *
 * 用法：
 *   node scripts/check-copy-length.mjs              # 只查前端语言包
 *   node scripts/check-copy-length.mjs --server     # 连后端插件语言包一起查（npm run copy:check）
 *   node scripts/check-copy-length.mjs --limit=20   # 临时收紧阈值
 *   node scripts/check-copy-length.mjs --all        # 连例外一起打印，便于复核
 *   node scripts/check-copy-length.mjs --hardcoded  # 附带「语言包之外的硬编码中文」清单（只提示）
 *
 * 语言包是 TS，Node 不能直接 import，这里与 check-i18n.mjs 一样用 esbuild 编译成 CJS 再求值。
 */

import { readdir, readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { build } from 'esbuild'

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const LOCALES = path.join(ROOT, 'src/locales/zh-CN')
const DEFAULT_LIMIT = 24

const args = process.argv.slice(2)
const getArg = (name) => args.find((a) => a.startsWith(`--${name}=`))?.split('=')[1]
const LIMIT = Number(getArg('limit') ?? DEFAULT_LIMIT)
const WITH_SERVER = args.includes('--server')
const SHOW_ALLOWED = args.includes('--all')
const WITH_HARDCODED = args.includes('--hardcoded')

/** 允许超过阈值的条目：`命名空间.key` → 理由。只列**真实超阈值**的条目，否则例外会慢慢变成垃圾桶。 */
const ALLOW = new Map([
  // 三个时间占位符（{hour}/{minute}/{second} 共 22 字）+ 日期标识，压到 24 只能丢字段
  ['cccms.crontab.editor.monthlyText', '3 个时间占位符 + 日期标识，无冗余可删'],
  ['cccms.crontab.editor.dailyText', '3 个时间占位符，无冗余可删'],
  ['cccms.crontab.editor.intervalAtMinuteText', '每 N 单位的「第 M 分 S 秒」，3 个占位符占比过高'],
])

/** 拍平嵌套语言包：`{ cccms: { user: { name: 'x' } } }` → `cccms.user.name`。 */
function flatten(obj, prefix = '', out = new Map()) {
  for (const [key, value] of Object.entries(obj ?? {})) {
    const full = prefix ? `${prefix}.${key}` : key
    if (value && typeof value === 'object') flatten(value, full, out)
    else if (typeof value === 'string') out.set(full, value)
  }
  return out
}

/** 逐个模块打包求值，避免依赖 `index.ts` 里的 `import.meta.glob`（esbuild 不支持）。 */
async function loadTsMessages(dir, base = '') {
  const messages = new Map()
  const entries = await readdir(path.join(dir, base), { withFileTypes: true })
  for (const entry of entries) {
    const rel = base ? `${base}/${entry.name}` : entry.name
    if (entry.isDirectory()) {
      for (const [k, v] of await loadTsMessages(dir, rel)) messages.set(k, v)
      continue
    }
    if (!entry.name.endsWith('.ts') || entry.name === 'index.ts') continue

    const result = await build({
      entryPoints: [path.join(dir, rel)],
      bundle: true,
      format: 'cjs',
      platform: 'node',
      write: false,
      logLevel: 'silent',
    })
    const mod = { exports: {} }
    new Function('module', 'exports', 'require', result.outputFiles[0].text) (mod, mod.exports, () => ({}))
    const ns = rel.replace(/\.ts$/, '').replace(/\//g, '.')
    for (const [k, v] of flatten(mod.exports.default ?? mod.exports, ns)) messages.set(k, v)
  }
  return messages
}

/** 后端语言包：`'key' => '文案',` 一行一条，只取含中文的单引号字符串。 */
async function loadPhpMessages(root) {
  const messages = new Map()
  const plugins = await readdir(root, { withFileTypes: true }).catch(() => [])

  const readLang = async (dir, ns) => {
    const files = await readdir(dir, { withFileTypes: true }).catch(() => [])
    for (const file of files) {
      if (!file.isFile() || !file.name.endsWith('.php')) continue
      const src = await readFile(path.join(dir, file.name), 'utf8')
      const fileNs = `${ns}.${file.name.replace(/\.php$/, '')}`
      for (const m of src.matchAll(/^\s*'([^']+)'\s*=>\s*'((?:\\.|[^'\\])*)'/gmu)) {
        messages.set(`${fileNs}.${m[1]}`, m[2].replace(/\\(['\\])/g, '$1'))
      }
    }
  }

  await readLang(path.join(root, 'lang/zh-CN'), 'server')
  for (const entry of plugins) {
    if (!entry.isDirectory()) continue
    await readLang(path.join(root, entry.name, 'lang/zh-CN'), `server.${entry.name}`)
  }
  return messages
}

const HAN = /[\u4e00-\u9fa5]/

/**
 * vue-i18n 的字面量插值：`{'{'}` 渲染成 `{`，`{'}'}` 渲染成 `}`。
 * 它们是转义残留、不是真实字符，按渲染结果计长度，否则一条含 3 个花括号的文案会凭空多出 12 字。
 */
const rendered = (text) => text.replace(/\{'([{}])'\}/g, '$1')

const rows = []

const addRows = (messages, source) => {
  for (const [key, text] of messages) {
    if (!HAN.test(rendered(text))) continue
    const shown = rendered(text)
    const len = Array.from(shown).length
    rows.push({ source, key, len, text: shown, allowed: ALLOW.has(key) })
  }
}

addRows(await loadTsMessages(LOCALES), 'frontend/src/locales/zh-CN')
if (WITH_SERVER) {
  addRows(await loadPhpMessages(path.resolve(ROOT, '../server/plugin')), 'server/plugin/*/lang/zh-CN')
}

/**
 * 硬编码中文扫描（只提示、不判失败）。
 *
 * 语言包之外的界面文案绕过了「≤24 字」这条规则，也绕过了 i18n：换语言时它会原样留在中文。
 * 但注释、用户录入示例、正则与日志文本无法静态区分，所以只做归档，避免「为了过检查而乱抽 key」。
 */
const COMMENT = /^\s*(\/\/|\/\*|\*|<!--)/

async function scanHardcoded(dir, base = '', found = []) {
  const entries = await readdir(path.join(dir, base), { withFileTypes: true }).catch(() => [])
  for (const entry of entries) {
    const rel = base ? `${base}/${entry.name}` : entry.name
    if (rel === 'locales') continue // 语言包已单独检查，避免重复计数
    if (entry.isDirectory()) {
      await scanHardcoded(dir, rel, found)
      continue
    }
    if (!/\.(vue|ts)$/.test(entry.name) || entry.name.endsWith('.d.ts')) continue
    if (rel.includes('__tests__') || /\.(spec|test)\.ts$/.test(entry.name)) continue // 测试名不是界面文案

    const src = await readFile(path.join(dir, rel), 'utf8')
    const lines = src.split('\n')
    for (const [i, line] of lines.entries()) {
      if (COMMENT.test(line)) continue
      // 字符串字面量（单/双/反引号），取含中文且超阈值的
      for (const m of line.matchAll(/'([^'\n]*)'|"([^"\n]*)"|`([^`\n]*)`/g)) {
        const text = rendered(m[1] ?? m[2] ?? m[3] ?? '')
        if (!HAN.test(text)) continue
        const len = Array.from(text).length
        if (len > LIMIT) found.push({ file: `src/${rel}`, line: i + 1, len, text })
      }
    }
  }
  return found
}

const over = rows.filter((r) => r.len > LIMIT)
const failed = over.filter((r) => !r.allowed)

const report = (list, title) => {
  if (!list.length) return
  console.log(`\n${title}`)
  for (const r of [...list].sort((a, b) => b.len - a.len)) {
    console.log(`  ${String(r.len).padStart(2)} 字  ${r.key}`)
    console.log(`        ${r.text}`)
  }
}

if (SHOW_ALLOWED) report(over.filter((r) => r.allowed), `例外条目（阈值 ${LIMIT} 字，已知且已说明原因）`)
report(failed, `超出 ${LIMIT} 字且无例外说明`)

console.log(
  `\n检查 ${rows.length} 条中文文案（${WITH_SERVER ? '前端 + 后端' : '仅前端'}），` +
    `超阈值 ${over.length} 条，其中待修 ${failed.length} 条。`
)

if (failed.length) {
  console.log('提示：先删冗余修饰，再考虑合并同义句；确实压不下去的，在 ALLOW 里补一条并写清理由。')
  process.exit(1)
}

if (WITH_HARDCODED) {
  const found = await scanHardcoded(path.join(ROOT, 'src'))
  const byFile = new Map()
  for (const item of found) byFile.set(item.file, (byFile.get(item.file) ?? 0) + 1)

  console.log(`\n硬编码中文超 ${LIMIT} 字：${found.length} 处（仅提示，不影响结果）`)
  for (const [file, count] of [...byFile].sort((a, b) => b[1] - a[1]).slice(0, 12)) {
    console.log(`  ${String(count).padStart(3)} 处  ${file}`)
  }
  if (byFile.size > 12) console.log(`  … 其余 ${byFile.size - 12} 个文件`)

  for (const item of [...found].sort((a, b) => b.len - a.len).slice(0, 20)) {
    console.log(`  ${item.file}:${item.line}（${item.len} 字）${item.text.slice(0, 40)}`)
  }
}
