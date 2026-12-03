import { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

export interface LogRow {
  id: number
  user_id: number
  username: string
  /** 1 成功 / 0 失败 */
  status: number
  /** 结果说明（登录失败原因 / 操作异常信息） */
  message: string
  method: string
  path: string
  node: string
  title: string
  params: string
  result: string
  ip: string
  ua: string
  status_code: number
  cost: number
  /** 一次请求（后端生成） */
  trace_id: string
  /** 一次用户操作（前端生成，多个请求共用） */
  action_id: string
  /** 一次页面会话（前端生成，刷新即换） */
  session_id: string
  /** 设备指纹（服务端由 WebGL/Canvas/字体/屏幕派生，跨请求一致） */
  device_fp?: string
  /** IP 地理国家（服务端 GeoIp） */
  country_ip?: string
  /** 风险等级 0 正常 / 1 注意 / 2 高风险 */
  risk_level?: number
  /** 详情接口附带：本次会话的设备画像 */
  client?: LogClientProfile | null
  create_time: string
}

/** 设备画像（一次会话一行，详情抽屉展示用） */
export interface LogClientProfile {
  id: number
  session_id: string
  user_id: number
  device_fp: string
  ip: string
  ua: string
  tz_client: string
  tz_ip: string
  lang: string
  country: string
  isp: string
  gpu: string
  screen: string
  hardware_concurrency: number
  webgl_hash: string
  canvas_hash: string
  fonts_hash: string
  /** 完整明细（屏幕/色深/触控/深浅色/自动化等） */
  client: Record<string, unknown> | null
  proxy_flag: number
  risk_level: number
  create_time: string
}

export function logList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult<LogRow>>('/log', params, config)
}

/** 导出 CSV（按当前筛选与数据范围；一律异步，结果到全局「导出任务」面板下载） */
export function logExport(params: Record<string, unknown>) {
  return http.get<{ async: true; task_id: number; total: number }>('/log/actions/export', params)
}

export function logDelete(ids: number[]) {
  return http.post<null>('/log/actions/batch-delete', { ids })
}

/**
 * 单条日志全文（详情抽屉）。
 *
 * 列表为了体积已裁掉 `params` / `result` / `ua`，打开详情时按 id 再取一次。
 * 后端该接口是 `#[NoAuth]`：能进日志页（`cccms:log:index`）就该能看详情；
 * 越权或不存在的 id 一律 404，不泄露行是否存在。
 */
export function logDetail(id: number) {
  return http.get<LogRow>(`/log/${id}`)
}

/** 一次用户操作的链路：本次操作触发的全部请求 */
export interface LogAction {
  action_id: string
  /** 记录所属会话（为空表示旧数据 / 未带会话头） */
  session_id: string
  total: number
  failed: number
  /** 本次操作各请求耗时之和（ms） */
  cost: number
  truncated: boolean
  list: LogRow[]
}

/** 按 action_id 聚合查看一次操作的全部日志 */
export function logAction(actionId: string) {
  return http.get<LogAction>('/log/action', { action_id: actionId })
}

/** 一次页面会话的轨迹（审计视角），游标分页 */
export interface LogSession {
  session_id: string
  /** 整个会话的记录数（受数据权限约束） */
  total: number
  next_cursor: number
  has_more: boolean
  list: LogRow[]
}

/** 按 session_id 读取会话轨迹；`after_id` 传上一页的 `next_cursor` */
export function logSession(params: { session_id: string; after_id?: number; limit?: number }) {
  return http.get<LogSession>('/log/session', params)
}

/** 登录安全分析（P2-13）：失败趋势 / TOP 用户名 / TOP IP / 异地登录 */
export interface LoginAnalysis {
  range: {
    start: string
    end: string
    /** hour = 窗口不超过 48 小时，day = 更长窗口 */
    granularity: 'hour' | 'day'
  }
  summary: {
    total: number
    success: number
    failed: number
    /** 百分比，已保留两位小数 */
    fail_rate: number
    users: number
    ips: number
  }
  trend: Array<{ bucket: string; success: number; failed: number }>
  top_users: Array<{ username: string; count: number }>
  top_ips: Array<{ ip: string; count: number }>
  ip_changes: Array<{ username: string; from_ip: string; to_ip: string; time: string }>
}

/**
 * 拉取登录分析。
 *
 * `days` 与 `start`/`end` 二选一：传了显式区间时后端优先用区间，
 * `days` 会被收敛到 [1, 90]。
 */
export function logLoginAnalysis(params: { days?: number; start?: string; end?: string } = {}) {
  return http.get<LoginAnalysis>('/log/login/analysis', params)
}

/** 设备 / 风险分析：设备交换 / 跨国跳跃 / 机房代理出口 */
export interface DeviceAnalysis {
  range: { start: string; end: string }
  summary: {
    total: number
    users: number
    devices: number
    countries: number
    proxy: number
    high_risk: number
    warn: number
    normal: number
  }
  risk_dist: Array<{ risk_level: number; count: number }>
  /** 设备指纹清单（出现最多的指纹 + 账号数/操作数/国家/风险） */
  top_devices: Array<{
    device_fp: string
    user_count: number
    log_count: number
    country: string
    risk_level: number
    last_time: string
  }>
  /** 国家分布 */
  country_dist: Array<{ country: string; count: number; users: number; high: number }>
  /** 最近的高风险操作明细 */
  recent_risk: Array<{
    id: number
    username: string
    ip: string
    path: string
    country_ip: string
    risk_level: number
    create_time: string
  }>
  device_swaps: Array<{ username: string; device_count: number; log_count: number }>
  country_jumps: Array<{ username: string; country_count: number; log_count: number }>
  proxy_users: Array<{ username: string; count: number }>
}

/** 拉取设备 / 风险分析（窗口同登录分析：days 或 start/end） */
export function logDeviceAnalysis(params: { days?: number; start?: string; end?: string } = {}) {
  return http.get<DeviceAnalysis>('/log/device/analysis', params)
}
