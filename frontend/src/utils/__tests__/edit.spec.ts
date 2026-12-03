import { describe, expect, it } from 'vitest'
import { formatLocalDate, isEditChanged, normalizeEditValue } from '@/utils/edit'

describe('行内编辑：值规整', () => {
  it('数字列：空值统一成 null，字符串数字转成 number', () => {
    expect(normalizeEditValue('number', undefined)).toBeNull()
    expect(normalizeEditValue('number', '')).toBeNull()
    expect(normalizeEditValue('number', null)).toBeNull()
    expect(normalizeEditValue('number', '12')).toBe(12)
    expect(normalizeEditValue('number', 0)).toBe(0)
  })

  it('数字列：非法数字回 null，而不是把 NaN 发给接口', () => {
    expect(normalizeEditValue('number', 'abc')).toBeNull()
    expect(normalizeEditValue('number', Number.NaN)).toBeNull()
  })

  it('开关列：任何真值都转成布尔', () => {
    expect(normalizeEditValue('switch', 1)).toBe(true)
    expect(normalizeEditValue('switch', 0)).toBe(false)
    expect(normalizeEditValue('switch', undefined)).toBe(false)
  })

  it('日期列：Date 按本地时区格式化成 yyyy-MM-dd（不是 UTC）', () => {
    // 本地时间 2026-03-01 00:30：直接 JSON.stringify 会变成 02-28T16:30Z，差一天
    expect(normalizeEditValue('date', new Date(2026, 2, 1, 0, 30))).toBe('2026-03-01')
    expect(normalizeEditValue('date', '2026-03-01')).toBe('2026-03-01')
    expect(normalizeEditValue('date', null)).toBeNull()
  })

  it('下拉列：清空保留空串（空串=清空，null=不修改，语义不同）', () => {
    expect(normalizeEditValue('select', '')).toBe('')
    expect(normalizeEditValue('select', null)).toBe('')
    expect(normalizeEditValue('select', 3)).toBe(3)
  })

  it('文本列：null / undefined 变空串，其余转字符串', () => {
    expect(normalizeEditValue('input', null)).toBe('')
    expect(normalizeEditValue(undefined, 42)).toBe('42')
  })
})

describe('行内编辑：是否真的改了', () => {
  it('null / undefined / 空串 视为同一个「空」', () => {
    expect(isEditChanged(null, '')).toBe(false)
    expect(isEditChanged(undefined, '')).toBe(false)
    expect(isEditChanged('', null)).toBe(false)
  })

  it('空 → 有值 算改动', () => {
    expect(isEditChanged(null, 'x')).toBe(true)
    expect(isEditChanged('', 0)).toBe(true)
  })

  it('同一个时刻的两个 Date 不算改动', () => {
    expect(isEditChanged(new Date(2026, 2, 1), new Date(2026, 2, 1, 18, 0))).toBe(false)
    expect(isEditChanged(new Date(2026, 2, 1), new Date(2026, 2, 2))).toBe(true)
  })

  it('数字与字符串数字不相等（0 与 "0" 是两种值，交给类型决定）', () => {
    expect(isEditChanged(0, '0')).toBe(true)
  })
})

describe('formatLocalDate', () => {
  it('月份 / 日期补零', () => {
    expect(formatLocalDate(new Date(2026, 0, 5))).toBe('2026-01-05')
  })
})
