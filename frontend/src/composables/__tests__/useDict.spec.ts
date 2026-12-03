import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({
  typeList: vi.fn(),
  dataList: vi.fn(),
}))

vi.mock('@/api/dict', () => ({
  dictTypeList: mocks.typeList,
  dictDataList: mocks.dataList,
}))

import { dictLabel, loadDictOptions } from '../useDict'
import { ensureLocaleMessages, i18n } from '@/locales'

describe('loadDictOptions', () => {
  beforeEach(() => {
    mocks.typeList.mockReset()
    mocks.dataList.mockReset()
  })

  it('先按标识解析类型 id，再取数据；停用的选项被过滤掉', async () => {
    mocks.typeList.mockResolvedValue({ total: 1, list: [{ id: 7, type: 'demo_status' }] })
    mocks.dataList.mockResolvedValue([
      { id: 1, type_id: 7, label: '启用', value: '1', sort: 1, status: 1 },
      { id: 2, type_id: 7, label: '停用', value: '0', sort: 2, status: 0 },
    ])

    await expect(loadDictOptions('demo_status')).resolves.toEqual([{ label: '启用', value: '1' }])
    expect(mocks.dataList).toHaveBeenCalledWith(7)
  })

  it('结果会被缓存：同一标识只查一次接口', async () => {
    mocks.typeList.mockResolvedValue({ total: 1, list: [{ id: 8, type: 'demo_cached' }] })
    mocks.dataList.mockResolvedValue([{ id: 1, type_id: 8, label: 'A', value: 'a', sort: 1, status: 1 }])

    await loadDictOptions('demo_cached')
    await loadDictOptions('demo_cached')

    expect(mocks.typeList).toHaveBeenCalledTimes(1)
    expect(mocks.dataList).toHaveBeenCalledTimes(1)
  })

  it('后端是 like 查询：必须精确匹配标识，不能命中前缀相同的另一个字典', async () => {
    mocks.typeList.mockResolvedValue({
      total: 2,
      list: [
        { id: 9, type: 'demo_stat' },
        { id: 10, type: 'demo_stats' },
      ],
    })
    mocks.dataList.mockResolvedValue([{ id: 1, type_id: 10, label: 'B', value: 'b', sort: 1, status: 1 }])

    await loadDictOptions('demo_stats')

    expect(mocks.dataList).toHaveBeenCalledWith(10)
  })

  it('标识不存在时返回空数组，不抛错', async () => {
    mocks.typeList.mockResolvedValue({ total: 0, list: [] })

    await expect(loadDictOptions('demo_missing')).resolves.toEqual([])
    expect(mocks.dataList).not.toHaveBeenCalled()
  })

  it('接口异常时静默返回空数组（字典不该阻断页面）', async () => {
    mocks.typeList.mockRejectedValue(new Error('boom'))

    await expect(loadDictOptions('demo_broken')).resolves.toEqual([])
  })
})

describe('dictLabel', () => {
  afterEach(() => {
    i18n.global.locale.value = 'zh-CN'
  })

  it('命中语言包 key 时按当前语言翻译', async () => {
    // 非默认语言是动态 chunk：切过去之前必须先等它注入（与 setLocale 的调用约定一致）
    await ensureLocaleMessages('en-US')
    i18n.global.locale.value = 'en-US'
    expect(dictLabel('cccms.user.enabled')).toBe('Enabled')

    i18n.global.locale.value = 'zh-CN'
    expect(dictLabel('cccms.user.enabled')).toBe('启用')
  })

  it('普通字面量原样返回（管理员在字典里直接填中文照常显示）', () => {
    expect(dictLabel('已归档')).toBe('已归档')
  })

  it('空值返回空串，避免下拉出现空白项', () => {
    expect(dictLabel('')).toBe('')
  })
})
