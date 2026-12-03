import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { AxiosResponse, InternalAxiosRequestConfig } from 'axios'

/**
 * 拦截器用例。
 *
 * 这里**不 mock axios 本身**，而是给真实实例换一个 adapter：
 * 拦截器是 axios 的组成部分，只有让它跑在真实实例上，才验证得到
 * 「响应体解包 / 令牌续期 / 401 清理」这些真正会出问题的分支。
 */
const mocks = vi.hoisted(() => ({
  messageError: vi.fn(),
  resetAfterLogout: vi.fn(),
  progressStart: vi.fn(),
  progressDone: vi.fn(),
}))

vi.mock('element-plus', () => ({
  ElMessage: { error: mocks.messageError, success: vi.fn(), warning: vi.fn() },
}))

vi.mock('@/locales', () => ({
  currentLocale: { value: 'zh-CN' },
  t: (key: string) => `t:${key}`,
}))

vi.mock('@/utils/progress', () => ({
  progressStart: mocks.progressStart,
  progressDone: mocks.progressDone,
}))

vi.mock('@/router', () => ({
  resetAfterLogout: mocks.resetAfterLogout,
}))

/**
 * jsdom 的 Blob 未实现 text()（生产浏览器 2020+ 都有），拦截器要靠它读 blob 错误体里的 JSON。
 * 这里用 FileReader 补一个最小实现，仅测试环境生效。
 */
if (typeof Blob !== 'undefined' && typeof FileReader !== 'undefined' && typeof Blob.prototype.text !== 'function') {
  Object.defineProperty(Blob.prototype, 'text', {
    value: function text(this: Blob): Promise<string> {
      return new Promise((resolve, reject) => {
        const reader = new FileReader()
        reader.onload = () => resolve(String(reader.result ?? ''))
        reader.onerror = () => reject(reader.error)
        reader.readAsText(this)
      })
    },
  })
}

import instance, { downloadFile, downloadFileByPost, http } from '@/api/request'
import { clearToken, CSRF_COOKIE, getToken, setToken } from '@/utils/auth'
import { resetTrace } from '@/utils/trace'

type AdapterConfig = InternalAxiosRequestConfig & { responseType?: string }

/** 用固定响应替换 adapter；返回最后一次请求的 config，便于断言请求头 */
function mockAdapter(response: Partial<AxiosResponse> & { data: unknown }, status = 200) {
  let lastConfig: AdapterConfig | undefined

  instance.defaults.adapter = (async (config: AdapterConfig) => {
    lastConfig = config
    return {
      data: response.data,
      status: response.status ?? status,
      statusText: 'OK',
      headers: response.headers ?? {},
      config,
    }
  }) as never

  return () => lastConfig
}

/**
 * 模拟传输层失败（axios 会把这类错误交给响应拦截器的 error 分支）。
 *
 * `options.beforeReject` 用来在「请求已发出、响应还没回来」这个窗口里改外部状态，
 * 复现多标签页 / 在途请求的竞态；`options.headers` 用于构造带响应头的错误响应。
 */
function mockAdapterFailure(
  status: number,
  data: unknown,
  options: { headers?: Record<string, string>; beforeReject?: () => void } = {},
) {
  instance.defaults.adapter = (async (config: AdapterConfig) => {
    options.beforeReject?.()
    return await Promise.reject({ response: { status, data, headers: options.headers ?? {} }, config })
  }) as never
}

describe('请求拦截器', () => {
  beforeEach(() => {
    clearToken()
    resetTrace()
    vi.clearAllMocks()
  })

  it('会话令牌经 HttpOnly Cookie 携带：请求不带 Authorization 头', async () => {
    setToken('abc123')
    const lastConfig = mockAdapter({ data: { code: 0, message: 'ok', data: null } })

    await http.get('/user')

    const headers = lastConfig()?.headers as unknown as Record<string, string>
    // 令牌不可被脚本读取/拼装：写进请求头等于把它暴露给 XSS
    expect(headers.Authorization).toBeUndefined()
    expect(headers['Accept-Language']).toBe('zh-CN')
  })

  it('写请求把 CSRF Cookie 复制进请求头（双提交）', async () => {
    document.cookie = `${CSRF_COOKIE}=csrf-abc; Path=/`
    const lastConfig = mockAdapter({ data: { code: 0, message: 'ok', data: null } })

    await http.post('/user/save', { username: 'x' })

    const headers = lastConfig()?.headers as unknown as Record<string, string>
    expect(headers['X-CSRF-Token']).toBe('csrf-abc')
  })

  it('读请求不带 CSRF 头（GET 不改状态，服务端也不校验）', async () => {
    document.cookie = `${CSRF_COOKIE}=csrf-abc; Path=/`
    const lastConfig = mockAdapter({ data: { code: 0, message: 'ok', data: null } })

    await http.get('/config/ui')

    const headers = lastConfig()?.headers as unknown as Record<string, string>
    expect(headers['X-CSRF-Token']).toBeUndefined()
  })

  it('写请求自动带幂等键（防双击重复落库），读请求不带', async () => {
    const lastConfig = mockAdapter({ data: { code: 0, message: 'ok', data: null } })

    await http.post('/user/save', { username: 'auto-key' })
    const writeHeaders = lastConfig()?.headers as unknown as Record<string, string>
    // 后端的格式要求：8-64 位字母 / 数字 / . _ -
    expect(writeHeaders['Idempotency-Key']).toMatch(/^[A-Za-z0-9._-]{8,64}$/)

    await http.get('/config/ui')
    const readHeaders = lastConfig()?.headers as unknown as Record<string, string>
    expect(readHeaders['Idempotency-Key']).toBeUndefined()
  })

  it('队列步进类写接口可关闭幂等键（否则后端重放首次响应，轮询永远拿不到 done）', async () => {
    const lastConfig = mockAdapter({ data: { code: 0, message: 'ok', data: null } })

    await http.post(
      '/demo/actions/sync',
      { corp_name: '企业A', batch_started_at: '' },
      { __noIdempotency: true },
    )

    const headers = lastConfig()?.headers as unknown as Record<string, string>
    // 空串＝显式「不要自动幂等」：拦截器不再生成 key，后端 trim 后按无幂等执行
    expect(headers['Idempotency-Key']).toBe('')
  })

  it('带上操作 / 会话 ID：同一页面的并发请求共用一个 action', async () => {
    const seen: Array<Record<string, string>> = []
    instance.defaults.adapter = (async (config: AdapterConfig) => {
      seen.push({ ...(config.headers as unknown as Record<string, string>) })
      return {
        data: { code: 0, message: 'ok', data: null },
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
      }
    }) as never

    await Promise.all([http.get('/config/ui'), http.get('/menu/routes')])

    expect(seen).toHaveLength(2)
    // 格式与后端 Cors::correlationId() 的校验规则一致
    expect(seen[0]['X-Action-Id']).toMatch(/^a\d{12}-[0-9a-f]{8}$/)
    expect(seen[1]['X-Action-Id']).toBe(seen[0]['X-Action-Id'])
    expect(seen[0]['X-Session-Id']).toMatch(/^s\d{12}-[0-9a-f]{8}$/)
    expect(seen[1]['X-Session-Id']).toBe(seen[0]['X-Session-Id'])
  })
})

describe('响应拦截器', () => {
  beforeEach(() => {
    clearToken()
    resetTrace()
    vi.clearAllMocks()
  })

  it('code = 0 时直接解包 data', async () => {
    mockAdapter({ data: { code: 0, message: 'ok', data: { id: 7 } } })

    await expect(http.get('/user/read')).resolves.toEqual({ id: 7 })
    expect(mocks.messageError).not.toHaveBeenCalled()
  })

  it('code != 0 时弹出后端消息并 reject（业务错误也走统一提示）', async () => {
    mockAdapter({ data: { code: 422, message: '用户名已存在', data: null } })

    await expect(http.post('/user/save', {})).rejects.toThrow('用户名已存在')
    expect(mocks.messageError).toHaveBeenCalledWith('用户名已存在')
  })

  it('code != 0 且后端没给消息时回落到通用文案', async () => {
    mockAdapter({ data: { code: 500, message: '', data: null } })

    await expect(http.get('/x')).rejects.toThrow('t:core.common.requestFailed')
  })

  it('非信封结构（没有 code 字段）原样返回', async () => {
    mockAdapter({ data: { raw: true } })

    await expect(http.get('/x')).resolves.toEqual({ raw: true })
  })

  it('X-Refresh-Token 静默替换本机令牌（滑动续期）', async () => {
    setToken('old-token')
    mockAdapter({
      data: { code: 0, message: 'ok', data: null },
      headers: { 'x-refresh-token': 'new-token' },
    })

    await http.get('/user')

    expect(getToken()).toBe('new-token')
  })

  it('空值的 X-Refresh-Token 不覆盖现有令牌', async () => {
    setToken('keep-me')
    mockAdapter({
      data: { code: 0, message: 'ok', data: null },
      headers: { 'x-refresh-token': '' },
    })

    await http.get('/user')

    expect(getToken()).toBe('keep-me')
  })
})

describe('错误分支', () => {
  beforeEach(() => {
    clearToken()
    resetTrace()
    vi.clearAllMocks()
    // 401 分支会用「当前 hash 是否已在登录页」做闸门，前一个用例跳到 #/login 后会残留，
    // 不重置的话后续用例都不再提示（表现为「后端无消息时用兜底文案」莫名其妙失败）
    window.location.hash = ''
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('401：清掉本机令牌、提示并跳登录页（同时重置动态路由）', async () => {
    setToken('expired')
    mockAdapterFailure(401, { message: '登录已过期' })

    await expect(http.get('/user')).rejects.toBeTruthy()

    expect(getToken()).toBe('')
    expect(mocks.messageError).toHaveBeenCalledWith('登录已过期')
    await vi.waitFor(() => {
      expect(mocks.resetAfterLogout).toHaveBeenCalled()
      // 会带上 ?redirect=<出错前的地址>，所以只断言落在登录页
      expect(window.location.hash).toMatch(/^#\/login/)
    })
  })

  it('401 且后端无消息时用「登录已过期」兜底文案', async () => {
    mockAdapterFailure(401, undefined)

    await expect(http.get('/user')).rejects.toBeTruthy()

    expect(mocks.messageError).toHaveBeenCalledWith('t:core.common.loginExpired')
  })

  it('旧令牌返回的 401 不清掉当前令牌（多标签页 / 在途请求竞态）', async () => {
    setToken('old-token')
    // 请求带着 old-token 发出，响应回来前另一个标签页已经登录成功、把令牌换成了 new-token
    mockAdapterFailure(
      401,
      { message: '登录状态已失效，请重新登录' },
      {
        beforeReject: () => setToken('new-token'),
      },
    )

    await expect(http.get('/user')).rejects.toBeTruthy()

    // 旧令牌的 401 属于过期请求：不能清掉刚登录的新令牌，也不该提示「登录已失效」
    expect(getToken()).toBe('new-token')
    expect(mocks.messageError).not.toHaveBeenCalled()
    expect(mocks.resetAfterLogout).not.toHaveBeenCalled()
  })

  it('错误响应里的 X-Refresh-Token 也要接住（否则续期链断掉）', async () => {
    setToken('old-token')
    mockAdapterFailure(422, { message: '参数错误' }, { headers: { 'x-refresh-token': 'fresh-token' } })

    await expect(http.post('/x', {})).rejects.toBeTruthy()

    expect(getToken()).toBe('fresh-token')
  })

  it('429：把后端的限流/锁定文案原样透出（登录失败双维度的前端表现）', async () => {
    mockAdapterFailure(429, { message: '登录失败次数过多，请 300 秒后再试' })

    await expect(http.post('/auth/login', {})).rejects.toBeTruthy()

    expect(mocks.messageError).toHaveBeenCalledWith('登录失败次数过多，请 300 秒后再试')
    // 429 不是鉴权失效，不能清令牌、不能跳登录页
    expect(getToken()).toBe('')
  })

  it('静默请求失败不弹提示、不推进度条（后台续期心跳不该冒红字）', async () => {
    mockAdapterFailure(422, { message: '参数错误' })

    await expect(http.get('/auth/me', undefined, { __silent: true })).rejects.toBeTruthy()

    expect(mocks.messageError).not.toHaveBeenCalled()
    expect(mocks.progressStart).not.toHaveBeenCalled()
  })

  it('静默请求的 401 仍然照常登出（登录失效不能被静默掉）', async () => {
    setToken('expired')
    mockAdapterFailure(401, { message: '登录已过期' })

    await expect(http.get('/auth/me', undefined, { __silent: true })).rejects.toBeTruthy()

    expect(getToken()).toBe('')
    expect(mocks.messageError).toHaveBeenCalledWith('登录已过期')
  })

  it('5xx 且后端无消息时给出可执行的兜底文案', async () => {
    mockAdapterFailure(503, undefined)

    await expect(http.get('/x')).rejects.toBeTruthy()

    expect(mocks.messageError).toHaveBeenCalledWith('t:core.common.serverBusy')
  })

  it('无响应（网络不可达）时提示网络错误', async () => {
    instance.defaults.adapter = (async () => {
      return await Promise.reject(new Error('Network Error'))
    }) as never

    await expect(http.get('/x')).rejects.toBeTruthy()

    expect(mocks.messageError).toHaveBeenCalledWith('t:core.common.networkError')
  })

  it('报错文案带上操作 ID（用户可直接到日志页检索本次操作）', async () => {
    mockAdapterFailure(500, { message: '数据库连接失败', action_id: 'a260918143012-a1b2c3d4' })

    await expect(http.get('/x')).rejects.toBeTruthy()

    expect(mocks.messageError).toHaveBeenCalledWith('数据库连接失败t:core.common.actionIdSuffix')
  })

  it('后端未返回 action_id 时回落到 trace_id，提示里至少要有一个可查的 ID', async () => {
    mockAdapterFailure(502, { message: 'bad gateway', trace_id: '260918143012-abcd1234' })

    await expect(http.get('/x')).rejects.toBeTruthy()

    expect(mocks.messageError).toHaveBeenCalledWith('bad gatewayt:core.common.actionIdSuffix')
  })
})

describe('业务错误（HTTP 200 + code != 0）', () => {
  beforeEach(() => {
    clearToken()
    resetTrace()
    vi.clearAllMocks()
  })

  it('同样把操作 ID 带进提示与抛出的错误里', async () => {
    mockAdapter({
      data: { code: 422, message: '用户名已存在', data: null, action_id: 'a260918143012-deadbeef' },
    })

    await expect(http.post('/user/save', {})).rejects.toThrow('用户名已存在t:core.common.actionIdSuffix')
    expect(mocks.messageError).toHaveBeenCalledWith('用户名已存在t:core.common.actionIdSuffix')
  })
})

describe('downloadFile', () => {
  let downloadedName = ''

  beforeEach(() => {
    clearToken()
    vi.clearAllMocks()
    downloadedName = ''

    Object.defineProperty(URL, 'createObjectURL', { value: vi.fn(() => 'blob:mock'), writable: true })
    Object.defineProperty(URL, 'revokeObjectURL', { value: vi.fn(), writable: true })
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      downloadedName = this.download
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('blob 响应保留完整响应体，文件名取 Content-Disposition（RFC 5987 优先）', async () => {
    mockAdapter({
      data: new Blob(['id,name']),
      headers: { 'content-disposition': "attachment; filename*=UTF-8''%E5%AF%BC%E5%87%BA.csv" },
    })

    await downloadFile('/log/export', { page: 1 })

    expect(downloadedName).toBe('导出.csv')
  })

  it('没有 filename* 时回落到普通 filename', async () => {
    mockAdapter({
      data: new Blob(['id,name']),
      headers: { 'content-disposition': 'attachment; filename="log-2026.csv"' },
    })

    await downloadFile('/log/export')

    expect(downloadedName).toBe('log-2026.csv')
  })

  it('完全没有 Content-Disposition 时用调用方给的兜底名', async () => {
    mockAdapter({ data: new Blob(['x']), headers: {} })

    await downloadFile('/log/export', undefined, 'fallback.csv')

    expect(downloadedName).toBe('fallback.csv')
  })

  it('POST blob 错误：响应体是 Blob 时解析出后端 message 再提示', async () => {
    mockAdapterFailure(422, new Blob([JSON.stringify({ code: 1, message: '所选登录账号下没有业务账号' })]))

    await expect(
      downloadFileByPost('/demo/export-template', { main_list: [], file_name: '模板' }),
    ).rejects.toBeTruthy()

    await vi.waitFor(() => {
      expect(mocks.messageError).toHaveBeenCalledWith('所选登录账号下没有业务账号')
    })
  })

  it('POST blob 错误：响应体不是合法 JSON 时提示通用错误', async () => {
    mockAdapterFailure(500, new Blob(['<html>oops</html>']))

    await expect(downloadFileByPost('/x')).rejects.toBeTruthy()

    await vi.waitFor(() => {
      expect(mocks.messageError).toHaveBeenCalledWith('t:core.common.serverBusy')
    })
  })
})

describe('GET 去重与重试', () => {
  beforeEach(() => {
    clearToken()
    resetTrace()
    vi.clearAllMocks()
  })

  /** 按调用序号依次返回不同结果；记录调用次数 */
  function mockAdapterSequence(steps: { status?: number; data: unknown; reject?: boolean }[]) {
    let calls = 0
    instance.defaults.adapter = (async (config: AdapterConfig) => {
      const step = steps[Math.min(calls, steps.length - 1)]
      calls += 1
      if (step.reject) {
        throw { response: { status: step.status ?? 500, data: step.data, headers: {} }, config }
      }
      return { data: step.data, status: step.status ?? 200, statusText: 'OK', headers: {}, config }
    }) as never
    return () => calls
  }

  it('并发的相同 GET 只发一次请求', async () => {
    let release: (() => void) | undefined
    const gate = new Promise<void>((resolve) => {
      release = resolve
    })
    let calls = 0
    instance.defaults.adapter = (async (config: AdapterConfig) => {
      calls += 1
      await gate
      return { data: { code: 0, message: 'ok', data: { v: 1 } }, status: 200, statusText: 'OK', headers: {}, config }
    }) as never

    const first = http.get('/dict/data', { type_id: 1 })
    const second = http.get('/dict/data', { type_id: 1 })
    release?.()

    await expect(Promise.all([first, second])).resolves.toEqual([{ v: 1 }, { v: 1 }])
    expect(calls).toBe(1)
  })

  it('带 signal 的 GET 不参与去重（列表页会主动取消）', async () => {
    const calls: string[] = []
    instance.defaults.adapter = (async (config: AdapterConfig) => {
      calls.push(String(config.url))
      return { data: { code: 0, message: 'ok', data: null }, status: 200, statusText: 'OK', headers: {}, config }
    }) as never

    const controller = new AbortController()
    await Promise.all([
      http.get('/user', {}, { signal: controller.signal }),
      http.get('/user', {}, { signal: controller.signal }),
    ])

    expect(calls).toHaveLength(2)
  })

  it('GET 遇到 5xx 会重试并最终成功，且不弹错误提示', async () => {
    const calls = mockAdapterSequence([
      { status: 500, data: { message: 'boom' }, reject: true },
      { status: 200, data: { code: 0, message: 'ok', data: 'fine' } },
    ])

    await expect(http.get('/config/ui')).resolves.toBe('fine')
    expect(calls()).toBe(2)
    expect(mocks.messageError).not.toHaveBeenCalled()
  })

  it('网络错误重试 2 次后仍失败，只提示一次网络错误', async () => {
    const calls = mockAdapterSequence([{ status: undefined, data: undefined, reject: true }])

    await expect(http.get('/config/ui')).rejects.toBeTruthy()

    expect(calls()).toBe(3)
    expect(mocks.messageError).toHaveBeenCalledTimes(1)
  })

  it('POST 失败不重试（后端没做幂等）', async () => {
    const calls = mockAdapterSequence([{ status: 500, data: { message: 'x' }, reject: true }])

    await expect(http.post('/user/save', {})).rejects.toBeTruthy()

    expect(calls()).toBe(1)
  })
})

describe('状态码兜底文案', () => {
  beforeEach(() => {
    clearToken()
    resetTrace()
    vi.clearAllMocks()
  })

  it('429 且后端无消息时提示限流', async () => {
    mockAdapterFailure(429, undefined)

    await expect(http.get('/x')).rejects.toBeTruthy()
    expect(mocks.messageError).toHaveBeenCalledWith('t:core.common.rateLimited')
  })

  it('403 且后端无消息时提示无权限', async () => {
    mockAdapterFailure(403, undefined)

    await expect(http.get('/x')).rejects.toBeTruthy()
    expect(mocks.messageError).toHaveBeenCalledWith('t:core.common.forbiddenRequest')
  })
})
