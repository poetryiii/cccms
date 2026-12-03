import { describe, expect, it } from 'vitest'
import {
  methodTone,
  pretty,
  riskKeyOf,
  riskTagTone,
  statusTag,
  statusTone,
  uaBrowserOf,
  uaOsOf,
} from '../log-format'

/**
 * 日志页展示口径。
 *
 * 这些规则原先是页面里的私有函数，没有任何覆盖 —— 但它们是**口径**：
 * 状态码怎么分色、UA 认成哪个浏览器、风险等级怎么措辞。
 * 写错不报错、不抛异常，只是整屏颜色说反话或把 Chrome 显示成 Safari。
 */
describe('log-format', () => {
  describe('pretty', () => {
    it('能解析的 JSON 缩进两格', () => {
      expect(pretty('{"a":1}')).toBe('{\n  "a": 1\n}')
    })

    it('解析不了的原样返回（被截断的 JSON 不能丢内容）', () => {
      expect(pretty('{"a":1,')).toBe('{"a":1,')
    })

    it('空值统一成破折号', () => {
      expect(pretty('')).toBe('—')
      expect(pretty(undefined)).toBe('—')
    })
  })

  describe('statusTag / statusTone', () => {
    it('2xx 成功、3xx 警告、4xx/5xx 失败', () => {
      expect(statusTag(200)).toBe('success')
      expect(statusTag(204)).toBe('success')
      expect(statusTag(302)).toBe('warning')
      expect(statusTag(404)).toBe('danger')
      expect(statusTag(500)).toBe('danger')
    })

    it('缺状态码按失败处理（宁可误报红，也不能把没响应的请求显示成绿）', () => {
      expect(statusTag(undefined)).toBe('danger')
      expect(statusTag(0)).toBe('danger')
    })

    it('文字色 class 与标签同色系', () => {
      expect(statusTone(200)).toBe('is-ok')
      expect(statusTone(301)).toBe('is-warn')
      expect(statusTone(500)).toBe('is-danger')
      expect(statusTone(undefined)).toBe('is-danger')
    })
  })

  describe('methodTone', () => {
    it('读 / 写 / 改 / 删 分开着色', () => {
      expect(methodTone('GET')).toBe('is-read')
      expect(methodTone('head')).toBe('is-read')
      expect(methodTone('POST')).toBe('is-create')
      expect(methodTone('PATCH')).toBe('is-update')
      expect(methodTone('delete')).toBe('is-delete')
      expect(methodTone('TRACE')).toBe('is-other')
    })
  })

  describe('uaOsOf', () => {
    it('按 UA 关键字识别系统', () => {
      expect(uaOsOf('Mozilla/5.0 (Windows NT 10.0; Win64; x64)')).toBe('Windows')
      expect(uaOsOf('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)')).toBe('iOS')
      expect(uaOsOf('Mozilla/5.0 (Linux; Android 14)')).toBe('Android')
      expect(uaOsOf('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)')).toBe('macOS')
      expect(uaOsOf('Mozilla/5.0 (X11; CrOS x86_64 14541.0.0)')).toBe('ChromeOS')
      expect(uaOsOf('Mozilla/5.0 (X11; Linux x86_64)')).toBe('Linux')
    })

    it('认不出来就返回空串（由上层兜底成 —，不要瞎猜）', () => {
      expect(uaOsOf('curl/8.4.0')).toBe('')
      expect(uaOsOf('')).toBe('')
    })
  })

  describe('uaBrowserOf', () => {
    it('先认微信内置浏览器，再认套壳 Edge / Opera', () => {
      expect(uaBrowserOf('Mozilla/5.0 MicroMessenger/8.0.42 Chrome/116.0.0.0')).toBe('微信 8')
      expect(uaBrowserOf('Mozilla/5.0 Chrome/116.0.0.0 Edg/116.0.1938.62')).toBe('Edge 116')
      expect(uaBrowserOf('Mozilla/5.0 Chrome/116.0.0.0 OPR/102.0.0.0')).toBe('Opera 102')
    })

    it('Chrome 优先于 Safari（Safari 的 UA 里也带 Safari 字样）', () => {
      expect(uaBrowserOf('Mozilla/5.0 Chrome/116.0.0.0 Safari/537.36')).toBe('Chrome 116')
      expect(uaBrowserOf('Mozilla/5.0 Version/17.0 Safari/605.1.15')).toBe('Safari 17')
      expect(uaBrowserOf('Mozilla/5.0 Firefox/118.0')).toBe('Firefox 118')
    })

    it('只保留主版本号', () => {
      expect(uaBrowserOf('Mozilla/5.0 Chrome/116.0.5845.97 Safari/537.36')).toBe('Chrome 116')
    })

    it('识别不出返回空串', () => {
      expect(uaBrowserOf('curl/8.4.0')).toBe('')
      expect(uaBrowserOf('')).toBe('')
    })
  })

  describe('riskKeyOf / riskTagTone', () => {
    it('0/1/2 对应正常 / 注意 / 高风险', () => {
      expect(riskKeyOf(0)).toBe('cccms.log.riskOk')
      expect(riskKeyOf(1)).toBe('cccms.log.riskWarn')
      expect(riskKeyOf(2)).toBe('cccms.log.riskHigh')
    })

    it('字符串等级同样生效（后端可能给 "2"）', () => {
      expect(riskKeyOf('2')).toBe('cccms.log.riskHigh')
      expect(riskTagTone('1')).toBe('warning')
    })

    it('空值与未知值按正常处理', () => {
      expect(riskKeyOf(undefined)).toBe('cccms.log.riskOk')
      expect(riskKeyOf(null as unknown as number)).toBe('cccms.log.riskOk')
      expect(riskTagTone(9)).toBe('success')
    })
  })
})
