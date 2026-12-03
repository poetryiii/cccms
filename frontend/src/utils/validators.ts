import type { FormItemRule } from 'element-plus'
import { lengthBetween, valueBetween } from './validate'

/**
 * el-form 规则工厂。
 *
 * 与 `utils/validate.ts` 的分工：
 *   - `validate.ts` 是纯判定函数（可单测、可复用在提交前的业务校验里）；
 *   - 本文件把它们包成 `FormItemRule`，只负责「什么时候触发、失败提示什么」。
 *
 * 文案一律传 i18n key（由页面 `t()` 后传入），**不要在这里写中文字面量** ——
 * 否则这批新代码会成为 i18n 校验的漏网之鱼。
 */
export function required(message: string, trigger: 'blur' | 'change' = 'blur'): FormItemRule {
  return { required: true, message, trigger }
}

/** 用正则校验；`reg` 传 `validate.ts` 里的函数 */
export function pattern(
  test: (value: string) => boolean,
  message: string,
  trigger: 'blur' | 'change' = 'blur',
): FormItemRule {
  return {
    trigger,
    validator: (_rule, value: unknown, callback) => {
      // 空值交给 required 规则：两条规则同时挂在空字段上会重复报错
      if (value === '' || value === null || value === undefined) {
        callback()
        return
      }
      if (!test(String(value))) {
        callback(new Error(message))
        return
      }
      callback()
    },
  }
}

/** 字符串长度区间 */
export function lengthOf(min: number, max: number, message: string, trigger: 'blur' | 'change' = 'blur'): FormItemRule {
  return pattern((value) => lengthBetween(value, min, max), message, trigger)
}

/** 数值区间 */
export function range(min: number, max: number, message: string, trigger: 'blur' | 'change' = 'blur'): FormItemRule {
  return {
    trigger,
    validator: (_rule, value: unknown, callback) => {
      if (value === '' || value === null || value === undefined) {
        callback()
        return
      }
      if (!valueBetween(Number(value), min, max)) {
        callback(new Error(message))
        return
      }
      callback()
    },
  }
}

/**
 * 异步唯一性校验（用户账号、岗位编码、菜单路径复用等）。
 *
 * `check` 返回 true 表示「已存在」，即校验失败。
 * 只在该字段真正有值时调用，避免编辑时把「自己」判成重复 —— 由调用方在 check 里排除自身 id。
 */
export function unique(
  check: () => Promise<boolean>,
  message: string,
  trigger: 'blur' | 'change' = 'blur',
): FormItemRule {
  let seq = 0
  return {
    trigger,
    // 不用 async validator：element-plus 的规则类型只允许同步返回值，异步要走 callback
    validator(_rule, value: unknown, callback) {
      if (value === '' || value === null || value === undefined) {
        callback()
        return
      }
      // 连续输入时只认最后一次的结果，先发后至的旧响应不能覆盖新结论
      const current = ++seq
      void (async () => {
        try {
          const exists = await check()
          if (current !== seq) {
            callback()
            return
          }
          callback(exists ? new Error(message) : undefined)
        } catch {
          // 查重接口失败时不阻断用户：宁可放过，也不能因为网络问题让人提交不了
          callback()
        }
      })()
    },
  }
}
