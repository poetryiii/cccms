/**
 * 图标注册表：`sys_menu.icon` 里存的名字 → RemixIcon 字体类名。
 *
 * 图标统一用 RemixIcon（`remixicon` 包，`<i class="ri-xxx-line">`）。
 *
 * 这张表有两个来源：一是历史上菜单里写进去的 `icon-xxx` 别名（必须还能渲染），
 * 二是前端内部沿用 `icon-*` 作为语义名（`stores/worktab.ts`、`router` meta、
 * `ArtUpload` / `ArtFormDialog` 等基础组件都按这个名字调用）。
 *
 * 新选的图标一律存 `ri-xxx-line`（`ArtIconPicker` 写回的就是字体类名）。
 * 若要新增内部图标，优先直接写字体类名；确实需要语义名时再加一条，避免表继续膨胀。
 *
 * 系统内置图标（表格 ArtTable、富文本编辑器 ArtRichEditor）仍用 element-plus 图标，不在此列。
 */
export const ICON_MAP: Record<string, string> = {
  'icon-settings': 'ri-settings-3-line',
  'icon-user': 'ri-user-line',
  'icon-safe': 'ri-lock-line',
  'icon-menu': 'ri-menu-line',
  'icon-tree': 'ri-building-2-line',
  'icon-badge': 'ri-id-card-line',
  'icon-book': 'ri-book-2-line',
  'icon-tool': 'ri-tools-line',
  'icon-file': 'ri-file-text-line',
  'icon-upload': 'ri-folder-open-line',
  'icon-clock': 'ri-time-line',
  'icon-code': 'ri-cpu-line',

  // 以下供设置面板 / 顶部栏等静态位置使用
  'icon-home': 'ri-home-5-line',
  'icon-briefcase': 'ri-briefcase-line',
  'icon-grid': 'ri-layout-grid-line',
  'icon-list': 'ri-list-check',
  'icon-monitor': 'ri-computer-line',
  'icon-bell': 'ri-notification-3-line',
  'icon-operation': 'ri-settings-4-line',
  'icon-management': 'ri-shield-user-line',
  'icon-magic': 'ri-magic-line',
  'icon-key': 'ri-key-2-line',
  'icon-timer': 'ri-timer-line',
  'icon-odometer': 'ri-speed-up-line',
  'icon-dataline': 'ri-line-chart-line',
  'icon-pie': 'ri-pie-chart-line',
  'icon-trend': 'ri-bar-chart-line',
  'icon-histogram': 'ri-bar-chart-box-line',
  'icon-tickets': 'ri-megaphone-line',
  'icon-refresh': 'ri-refresh-line',
  'icon-refresh-right': 'ri-refresh-line',
  'icon-fold': 'ri-menu-fold-line',
  'icon-expand': 'ri-menu-unfold-line',
  'icon-fullscreen': 'ri-fullscreen-line',
  'icon-fullscreen-exit': 'ri-fullscreen-exit-line',
  'icon-search': 'ri-search-line',
  'icon-plus': 'ri-add-line',
  'icon-close': 'ri-close-line',
  'icon-moon': 'ri-moon-line',
  'icon-sunny': 'ri-sun-line',
  'icon-logout': 'ri-logout-box-r-line',
  'icon-arrow-down': 'ri-arrow-down-s-line',
  'icon-more': 'ri-more-2-fill',
  'icon-rank': 'ri-award-line',
  'icon-sort': 'ri-sort-asc',
  'icon-user-filled': 'ri-user-fill',
  'icon-edit': 'ri-edit-line',
  'icon-delete': 'ri-delete-bin-line',
  'icon-download': 'ri-download-2-line',
  'icon-picture': 'ri-image-line',
  'icon-check': 'ri-check-line',
  'icon-warning': 'ri-alert-line',
  'icon-view': 'ri-eye-line',
  'icon-hide': 'ri-eye-off-line',
  'icon-upload-filled': 'ri-upload-2-line',
}

/**
 * 按名字取 RemixIcon 类名；找不到时回退到菜单图标，避免渲染空白。
 * 传入的既可以是 `icon-xxx`（菜单存储值），也可以是直接的 `ri-xxx-line` 类名。
 */
export function resolveIcon(name?: string): string {
  if (!name) {
    return 'ri-menu-line'
  }
  if (name.startsWith('ri-')) {
    return name
  }
  return ICON_MAP[name] ?? ICON_MAP[`icon-${name}`] ?? 'ri-menu-line'
}
