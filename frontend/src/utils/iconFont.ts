/**
 * 图标字体的「两级加载」。
 *
 * 首屏只带一个**子集**（源码里真正用到的几十个字形，约 5 KB，见 `scripts/build-icon-font.mjs`）。
 * 但图标名字有两种来源是构建期看不到的：
 *
 * 1. `sys_menu.icon` —— 数据库里配的，可能是任意 `ri-xxx`；
 * 2. 图标选择器 —— 用户现场挑，理论上能挑到 3200 多个里的任何一个。
 *
 * 所以这里提供一条兜底路径：真遇到子集外的图标时，**按需**把全量字体（约 160 KB）拉一次，
 * 拉到后给 `<html>` 挂 `.icon-font-full`，全站图标统一切到全量族（超集，不会再有缺字）。
 * 没遇到就一个字节都不下载 —— 这也是为什么全量字体没有写成 `@font-face`，
 * 而是用 `FontFace` 在 JS 里创建。
 */
import subsetManifest from '@/assets/fonts/remixicon-subset.json'

/** 首屏子集里的图标名（`ri-xxx-line` 形式） */
const SUBSET = new Set(subsetManifest as string[])

/** 判断某个图标是否已在首屏子集里（子集内有就永远不需要全量字体） */
export function isIconInSubset(name: string): boolean {
  return SUBSET.has(name)
}

let fullFontPromise: Promise<boolean> | null = null

/** 全量字体是否已就绪（就绪后所有图标都能渲染，不用再判断） */
export function isFullIconFontReady(): boolean {
  return document.documentElement.classList.contains('icon-font-full')
}

/**
 * 确保全量图标字体可用。
 *
 * 并发调用只会真正下载一次；失败时把 promise 复位，下次再遇到缺字还能重试
 * （离线 / 资源 404 时不要变成「一次失败永久缺字」）。
 *
 * @returns 是否可用（失败返回 false，调用方可以据此降级提示）
 */
export function ensureFullIconFont(): Promise<boolean> {
  if (isFullIconFontReady()) {
    return Promise.resolve(true)
  }
  if (fullFontPromise) {
    return fullFontPromise
  }

  fullFontPromise = (async () => {
    try {
      const url = new URL('../assets/fonts/remixicon-full.woff2', import.meta.url).href
      const face = new FontFace('remixicon-full', `url(${url})`, {
        style: 'normal',
        weight: 'normal',
        display: 'block',
      })
      await face.load()
      document.fonts.add(face)
      document.documentElement.classList.add('icon-font-full')
      return true
    } catch {
      fullFontPromise = null
      return false
    }
  })()

  return fullFontPromise
}
