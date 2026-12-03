/**
 * 分页口径（与后端 `PageInput` 对齐）。
 *
 * 后端 `PageInput::MAX_LIMIT` 是 200，且**是静默截断**：请求 `limit=500` 只会回到 200 条，
 * 响应体又只有 `{ total, list }`，不回显生效的 limit —— 前端若按 500 算总页数，
 * 后段数据就永远翻不到（第 k 页实际取的是 offset (k-1)*200，可触达行数远小于 total）。
 *
 * 所以「每页条数」从任何来源进来（后台 `ui.page_size`、localStorage 里的旧记忆、
 * 页面显式传参）都要先过这里，不能只在请求层拦。
 */

/** 单页条数上限：与后端 `PageInput::MAX_LIMIT` 同口径，改这里必须同步改后端 */
export const MAX_PAGE_SIZE = 200

/**
 * 把任意来源的每页条数收进合法区间。
 *
 * 非数字 / 0 / 负数一律回退到 `fallback`：`ui.page_size` 配成 0 表示「没填」，
 * 不能当 0 条/页发给后端（后端会按默认值处理，前端却按 0 算页数）。
 */
export function clampPageSize(value: unknown, fallback = 15): number {
  const num = Math.floor(Number(value))
  if (!Number.isFinite(num) || num <= 0) {
    return fallback
  }
  return Math.min(num, MAX_PAGE_SIZE)
}
