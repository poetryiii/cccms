import { defineConfig, devices } from '@playwright/test'

/**
 * E2E 配置（只跑 smoke）。
 *
 * 为什么只做 smoke：单元测试覆盖的是 composable / store / utils 的纯逻辑，而"前后端契约 +
 * 动态路由 + 权限渲染"这一层只能靠真浏览器验证 —— 路由守卫里那几个坑（刷新落 404 兜底、
 * 403 页自循环、换账号残留菜单）历史上都真实坏过，却没有自动化回归。
 * 这里固定 4 条主链路，跑得快、失败信息明确，不做穷举。
 *
 * 被测对象是 **Vite dev server**（5173），它把 /api 代理到后端 8787：
 * 这样测试跑的是源码，不用先构建；后端需另外启动（CI 里由 job 负责）。
 */
const baseURL = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5173'

export default defineConfig({
  testDir: './e2e',
  // 一个用例最多 30s：默认后端响应很快，超时说明是真的卡住了
  timeout: 30_000,
  expect: { timeout: 10_000 },
  // 用例之间共享同一个后端与数据库，串行执行避免互相污染
  fullyParallel: false,
  workers: 1,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    locale: 'zh-CN',
    timezoneId: 'Asia/Shanghai',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: {
    command: 'npm run dev -- --host 127.0.0.1 --port 5173',
    url: baseURL,
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
})
