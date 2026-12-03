import { beforeEach, describe, expect, it } from 'vitest'
import { idempotencyKeyFor, needsIdempotency, resetIdempotencyCache } from '@/utils/idempotency'

/** 后端 `middleware/Idempotency` 的校验口径，前端生成的键必须能过 */
const BACKEND_PATTERN = /^[A-Za-z0-9._-]{8,64}$/

const BASE = 1_700_000_000_000

describe('幂等键自动生成', () => {
  beforeEach(() => {
    resetIdempotencyCache()
  })

  it('只有写方法需要幂等键', () => {
    expect(needsIdempotency('get')).toBe(false)
    expect(needsIdempotency('POST')).toBe(true)
    expect(needsIdempotency('put')).toBe(true)
    expect(needsIdempotency('delete')).toBe(true)
    expect(needsIdempotency('patch')).toBe(true)
  })

  it('窗口内的同内容请求复用同一个键（双击 / 重发）', () => {
    const a = idempotencyKeyFor('post', '/user/save', { username: 'x' }, BASE)
    const b = idempotencyKeyFor('post', '/user/save', { username: 'x' }, BASE + 1500)

    expect(a).toBe(b)
  })

  it('窗口边界（固定分桶会漏掉的那种情况）也能复用', () => {
    // 两个时刻间隔 200ms 但跨了 3 秒的整数倍
    const a = idempotencyKeyFor('post', '/user/save', { username: 'x' }, 2_999 * 3000 - 100)
    const b = idempotencyKeyFor('post', '/user/save', { username: 'x' }, 2_999 * 3000 + 100)

    expect(a).toBe(b)
  })

  it('超出窗口得到不同的键（两次真实操作）', () => {
    const a = idempotencyKeyFor('post', '/user/save', { username: 'x' }, BASE)
    const b = idempotencyKeyFor('post', '/user/save', { username: 'x' }, BASE + 3000)

    expect(a).not.toBe(b)
  })

  it('内容不同则键不同（同一接口连续保存两条不同数据）', () => {
    const a = idempotencyKeyFor('post', '/user/save', { username: 'x' }, BASE)
    const b = idempotencyKeyFor('post', '/user/save', { username: 'y' }, BASE)

    expect(a).not.toBe(b)
  })

  it('对象键顺序不影响结果（同一份数据的两种构造）', () => {
    const a = idempotencyKeyFor('post', '/user/save', { a: 1, b: 2 }, BASE)
    const b = idempotencyKeyFor('post', '/user/save', { b: 2, a: 1 }, BASE)

    expect(a).toBe(b)
  })

  it('路径不同则键不同（不同接口复用同一份请求体）', () => {
    const a = idempotencyKeyFor('post', '/user/save', { id: 1 }, BASE)
    const b = idempotencyKeyFor('post', '/role/save', { id: 1 }, BASE)

    expect(a).not.toBe(b)
  })

  it('生成的键能过后端的格式校验', () => {
    const key = idempotencyKeyFor('delete', '/user/delete', { id: 9 }, BASE)

    expect(BACKEND_PATTERN.test(key)).toBe(true)
    expect(key.length).toBeLessThanOrEqual(64)
  })

  it('FormData 用字段名 + 文件名做指纹（文件内容不参与）', () => {
    const build = (name: string) => {
      const form = new FormData()
      form.append('remark', 'hello')
      form.append('file', new File(['x'], name))
      return form
    }

    const a = idempotencyKeyFor('post', '/file/upload', build('a.png'), BASE)
    const b = idempotencyKeyFor('post', '/file/upload', build('a.png'), BASE)
    const c = idempotencyKeyFor('post', '/file/upload', build('b.png'), BASE)

    expect(a).toBe(b)
    expect(a).not.toBe(c)
  })

  it('空请求体与无请求体等价', () => {
    const a = idempotencyKeyFor('post', '/notice/mark-read', undefined, BASE)
    const b = idempotencyKeyFor('post', '/notice/mark-read', null, BASE)

    expect(a).toBe(b)
  })
})
