import { expect, test, type Page } from '@playwright/test'

/**
 * 主链路 smoke（4 条）。
 *
 * 覆盖的都是「代码注释里反复强调曾经坏过」的路径：
 *   1. 未登录访问受限页必须回登录页（守卫）；
 *   2. 登录失败要有明确提示（不是静默）；
 *   3. 登录成功可进入后台并打开列表（前后端契约 + 动态路由注册）；
 *   4. 会话恢复：刷新后用 HttpOnly Cookie 换回内存令牌，仍在后台
 *      （守卫首帧落 404 兜底后按 path 重导航）。
 *
 * 账号来自种子数据（`db/seed.sql`），见 README「默认账号」。
 */
const USERNAME = process.env.E2E_USERNAME ?? 'admin'
const PASSWORD = process.env.E2E_PASSWORD ?? 'admin123'

/** 填表登录（不等待结果，由调用方断言） */
async function submitLogin(page: Page, password = PASSWORD): Promise<void> {
  await page.goto('/#/login')

  // 用户名 / 密码框是表单里前两个输入；验证码默认关闭（security.login_captcha = false）
  await page.locator('.el-input__inner').first().fill(USERNAME)
  await page.locator('input[type="password"]').fill(password)
  await page.locator('.login-submit').click()
}

test.describe('后台主链路', () => {
  test('未登录访问受限页 → 回到登录页', async ({ page }) => {
    await page.goto('/#/user')

    // 守卫会把目标路径塞进 redirect，便于登录后跳回
    await expect(page).toHaveURL(/#\/login/)
    await expect(page.locator('.login-submit')).toBeVisible()
  })

  test('密码错误 → 给出提示且停留在登录页', async ({ page }) => {
    await submitLogin(page, 'definitely-wrong-password')

    await expect(page.locator('.el-message--error')).toBeVisible()
    await expect(page).toHaveURL(/#\/login/)
  })

  test('登录成功 → 进入后台并可打开用户列表', async ({ page }) => {
    await submitLogin(page)

    // 登录成功后不再停留在登录页（默认落地工作台，也可能回 redirect）
    await expect(page).not.toHaveURL(/#\/login/, { timeout: 20_000 })

    // 动态路由由后端菜单注册；用户列表页是复核"接口 + 权限 + 表格"最经济的一页
    await page.goto('/#/user')
    await expect(page.locator('.art-table')).toBeVisible({ timeout: 20_000 })
    await expect(page.locator('.el-table__row').first()).toBeVisible({ timeout: 20_000 })
  })

  test('刷新后保持登录（Cookie 会话恢复 + 守卫重导航）', async ({ page }) => {
    await submitLogin(page)
    await expect(page).not.toHaveURL(/#\/login/, { timeout: 20_000 })

    await page.reload()

    // 刷新时首帧会先落 404 兜底，守卫注册完动态路由后按 path 重新导航
    await expect(page).not.toHaveURL(/#\/login/, { timeout: 20_000 })
    await expect(page.locator('.el-menu')).toBeVisible({ timeout: 20_000 })
  })
})
