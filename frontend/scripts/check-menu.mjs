/**
 * 校验「菜单种子 → 前端页面」的路径一致性。
 *
 * 为什么需要它：`router/index.ts` 用 `import.meta.glob` 做**精确 key 匹配**，
 * 菜单里的 `component` 与实际文件差一个连字符/下划线，路由就不会注册 ——
 * 表现是「点菜单进 404」，而且构建、类型检查、单元测试全都不会报错。
 * 这类问题只能靠「把菜单声明和磁盘文件对一遍」发现。
 *
 * 退出码：0 = 全部存在；1 = 有缺失。
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const pagesDir = resolve(here, '../src/pages')
const pluginDir = resolve(here, '../../server/plugin')

if (!existsSync(pluginDir)) {
  console.log('未找到 server/plugin，跳过菜单校验')
  process.exit(0)
}

const components = []
for (const entry of readdirSync(pluginDir, { withFileTypes: true })) {
  if (!entry.isDirectory()) {
    continue
  }
  const menuFile = resolve(pluginDir, entry.name, 'db/menu.php')
  if (!existsSync(menuFile)) {
    continue
  }

  const source = readFileSync(menuFile, 'utf8')
  for (const match of source.matchAll(/'component'\s*=>\s*'([^']+)'/g)) {
    components.push({ plugin: entry.name, component: match[1] })
  }
}

const missing = components.filter(
  ({ component }) => !existsSync(resolve(pagesDir, `${component}.vue`))
)

if (missing.length === 0) {
  console.log(`菜单组件校验通过：${components.length} 条全部存在`)
  process.exit(0)
}

console.error(`菜单组件校验失败：${missing.length}/${components.length} 条找不到页面`)
for (const item of missing) {
  console.error(`  ${item.plugin}: component => '${item.component}'  缺少 src/pages/${item.component}.vue`)
}
console.error('提示：目录用 kebab-case（data-rule），权限 slug 用 snake_case（data_rule），两者不要混用')
process.exit(1)
