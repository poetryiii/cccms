#!/usr/bin/env node
/**
 * 图标用量测算（`npm run icons:report`）。
 *
 * 回答三个问题，都只靠静态扫描：
 *
 * 1. **子集化省了多少**：`remixicon` 是全量 3200+ 字形，全站实际只用几十个，
 *    把「用到 / 全量」和字体体积放一起看就知道值不值。
 * 2. **有没有写错的图标名**：`ri-xxx-line` 写错一个字母不会报错，只会静默渲染成空白方块 ——
 *    这里拿 `remixicon.css` 里的类名做白名单，把拼错的名字直接列出来。
 * 3. **子集字体是不是过期了**：子集字体由 `npm run icons:build` 生成，
 *    增删图标后没重新生成，新图标就会变成空白方块 —— 这里比对清单，不一致直接退出 1。
 *
 * 退出码：拼错图标名 / 子集清单过期时返回 1（可直接进 CI）；只做统计时返回 0。
 */
import { existsSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { ROOT, SRC, loadFontIcons, loadFontSizes, scanUsage } from './icon-scan.mjs'

/** 子集构建产物：清单用来判断「字体是否还跟得上源码」 */
const SUBSET_MANIFEST = join(SRC, 'assets/fonts/remixicon-subset.json')
const SUBSET_FONT = join(SRC, 'assets/fonts/remixicon-subset.woff2')

function main() {
  const fontIcons = loadFontIcons()
  const { used, perFile, mapKeys, usedAliases } = scanUsage()

  const missingIcons = [...used.keys()].filter((name) => !fontIcons.has(name)).sort()
  const unknownAliases = [...usedAliases].filter((name) => !mapKeys.has(name)).sort()

  const fontSizes = loadFontSizes()
  const glyphsTotal = fontIcons.size
  const glyphsUsed = used.size
  const ratio = ((glyphsUsed / glyphsTotal) * 100).toFixed(1)

  console.log('\n=== 图标用量测算 ===\n')
  console.log(`字体图标总量：${glyphsTotal} 个字形`)
  console.log(`源码实际引用：${glyphsUsed} 个（${ratio}%），共出现 ${[...used.values()].reduce((a, b) => a + b, 0)} 次`)
  console.log(`涉及文件：${perFile.size} 个`)
  console.log(`别名（icon-xxx）：引用 ${usedAliases.size} 个，映射表登记 ${mapKeys.size} 个`)

  const top = [...used.entries()].sort((a, b) => b[1] - a[1]).slice(0, 10)
  console.log('\n用得最多的 10 个：')
  for (const [name, count] of top) {
    console.log(`  ${String(count).padStart(4)} × ${name}`)
  }

  console.log('\n字体体积（node_modules，未压缩）：')
  for (const item of fontSizes) {
    console.log(`  ${(item.bytes / 1024).toFixed(0).padStart(5)} KB  ${item.name}`)
  }
  const woff2 = fontSizes.find((item) => item.name.endsWith('.woff2'))
  if (woff2) {
    const scaled = Math.ceil((woff2.bytes * glyphsUsed) / glyphsTotal)
    console.log(
      `\n若按用量子集化（粗略线性估算）：woff2 约 ${(scaled / 1024).toFixed(0)} KB，` +
        `可省约 ${((woff2.bytes - scaled) / 1024).toFixed(0)} KB（首次加载后浏览器会缓存，收益主要在首屏）`,
    )
  }

  // 实际产物：子集字体比估算小得多，这里给个真实数字
  const driftIcons = checkSubset([...used.keys()])

  if (missingIcons.length > 0) {
    console.log(`\n✗ 以下 ${missingIcons.length} 个图标名在 remixicon 里不存在（会渲染成空方块）：`)
    for (const name of missingIcons) {
      const files = [...perFile.entries()].filter(([, set]) => set.has(name)).map(([file]) => file)
      console.log(`  ${name}  ← ${files.join(', ') || '（来自 icon.ts 映射表）'}`)
    }
  }

  if (unknownAliases.length > 0) {
    console.log(`\n! 以下 ${unknownAliases.length} 个别名不在 utils/icon.ts 的映射表里（菜单图标会显示为空）：`)
    console.log(`  ${unknownAliases.slice(0, 20).join(', ')}${unknownAliases.length > 20 ? ' …' : ''}`)
  }

  if (driftIcons.length > 0) {
    console.log(`\n✗ 子集字体与源码不一致（${driftIcons.length} 个图标未包含），请执行 npm run icons:build：`)
    console.log(`  ${driftIcons.slice(0, 20).join(', ')}${driftIcons.length > 20 ? ' …' : ''}`)
  }

  console.log('')
  if (missingIcons.length > 0 || driftIcons.length > 0) {
    process.exit(1)
  }
}

/**
 * 比对子集清单与实际用量。
 *
 * 返回「源码用了但子集里没有」的图标名；清单不存在时视为全部缺失（提示去生成）。
 */
function checkSubset(names) {
  if (!existsSync(SUBSET_MANIFEST) || !existsSync(SUBSET_FONT)) {
    return names
  }
  let built
  try {
    built = JSON.parse(readFileSync(SUBSET_MANIFEST, 'utf8'))
  } catch {
    return names
  }
  const builtSet = new Set(built)
  const fontKb = (statSync(SUBSET_FONT).size / 1024).toFixed(1)
  console.log(`\n子集字体：${relative(ROOT, SUBSET_FONT).replace(/\\/g, '/')}，${fontKb} KB，含 ${builtSet.size} 个图标`)
  return names.filter((name) => !builtSet.has(name)).sort()
}

main()
