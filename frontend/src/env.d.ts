/// <reference types="vite/client" />

declare module '*.vue' {
  import type { DefineComponent } from 'vue'
  // 不写泛型实参：默认即为最宽松的组件类型，同时避免 no-empty-object-type 报错
  const component: DefineComponent
  export default component
}

interface ImportMetaEnv {
  /** 管理端接口前缀（含版本号，如 /api/v1） */
  readonly VITE_API_BASE: string
  /** 对外集成端点前缀（不含版本号，如 /api）；调用方在本仓库之外的接口走它 */
  readonly VITE_PUBLIC_API_BASE?: string
  /** 实时推送通道：'sse'（默认）| 'ws'，见 .env.development / .env.production */
  readonly VITE_REALTIME_DRIVER?: 'sse' | 'ws'
  /** SSE 地址；留空按协议回落（https → /sse/stream，http → 直连本实例 SSE 端口） */
  readonly VITE_SSE_URL?: string
  /** WebSocket 地址；留空直连本实例 WS 端口（相对地址会按页面协议补成 ws/wss） */
  readonly VITE_WS_URL?: string
  /**
   * 实例号：本地后端是第几份部署就填几，决定 dev 代理目标与 dev server 端口。
   * 不填按 1；生产构建不需要（同域反代，端口由 Nginx 决定）。
   * 规则见 `server/config/ports.php`。
   */
  readonly VITE_INSTANCE?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}

/** 构建期注入的发版标识（vite.config.ts 的 buildVersionFile） */
declare const __BUILD_ID__: string

/** 构建期注入的实例号（vite.config.ts 的 define），用于推导本实例的 SSE / WS 端口 */
declare const __CCCMS_INSTANCE__: number
