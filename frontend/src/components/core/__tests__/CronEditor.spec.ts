import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ElementPlus, { ElSelect } from 'element-plus'
import { i18n } from '@/locales'
import CronEditor from '../CronEditor.vue'

/**
 * 编辑器回显契约：任务列表里已有的大量表达式（每分钟 / 每小时 / 带秒偏移的每 N 分钟）
 * 打开编辑弹窗时必须落到可读的周期上，不能落到「自定义表达式」。
 *
 * 只断言「下拉选中的周期」与「回显不篡改表达式」，具体文案由 `cron.spec.ts` 覆盖。
 */
async function boot(expression: string) {
  const wrapper = mount(CronEditor, {
    props: { modelValue: expression },
    global: { plugins: [ElementPlus, i18n] },
    attachTo: document.body,
  })

  await flushPromises()

  return wrapper
}

describe('CronEditor 回显', () => {
  it('常见表达式识别成简单周期，而不是自定义', async () => {
    const cases: Array<[string, string]> = [
      ['0 * * * * *', 'every_minute'], // 每分钟
      ['0 */1 * * * *', 'every_minute'], // 每 1 分钟（等价写法）
      ['0 30 * * * *', 'hourly'], // 每小时的第 30 分
      ['0 0 * * * *', 'hourly'], // 每小时整点
      ['30 */10 * * * *', 'every_n_minutes'], // 每 10 分钟的第 30 秒
      ['0 0 */6 * * *', 'every_n_hours'],
    ]

    for (const [expression, expected] of cases) {
      const wrapper = await boot(expression)

      expect(wrapper.findComponent(ElSelect).props('modelValue'), `${expression} 应识别为 ${expected}`).toBe(expected)
      wrapper.unmount()
    }
  })

  it('回显不篡改表达式（除等价的 */1 归一到 * 外，保持调度相位）', async () => {
    for (const expression of ['0 * * * * *', '0 30 * * * *', '30 */10 * * * *', '0 0 */6 * * *']) {
      const wrapper = await boot(expression)
      // 周期与时间都由表达式反推，不能反过来改表达式
      expect(wrapper.props('modelValue'), `${expression} 不应被改写`).toBe(expression)
      wrapper.unmount()
    }
  })

  it('说明文案与任务列表同源（每 10 分钟的第 30 秒）', async () => {
    const wrapper = await boot('30 */10 * * * *')

    expect(wrapper.text()).toContain('每 10 分钟的第 30 秒执行')
    wrapper.unmount()
  })
})
