/**
 * 文本处理小工具。
 */

/**
 * 多行文本 → 非空行数组（去首尾空白、丢空行）。
 *
 * 业务表单的「来源 / 标题 / 卖点」都是 textarea 一行一条，
 * 原来三处各写一份 `.split('\n').map(trim).filter(...)`，口径必须一致
 * （否则同样的输入在不同输入框里会得到不同条数）。
 */
export function splitLines(text: string): string[] {
  return text
    .split('\n')
    .map((item) => item.trim())
    .filter((item) => item !== '')
}
