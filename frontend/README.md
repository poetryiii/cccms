# CCCMS 前端

Vue 3.5 + Vite 5 + TypeScript 5 + Element Plus 2 + Tailwind CSS 4 + Pinia。

后台的页面、基座组件与请求层都在这里；后端的安装与启动见 [根目录 README](../README.md)。

---

## 快速开始

```bash
npm ci
npm run dev        # http://localhost:5173，/api 代理到后端 8787
npm run build      # vue-tsc --noEmit + vite build，产物 dist/
```

后端必须先在 `8787` 起来（`cd ../server && php start.php start`），否则所有请求都会代理失败。

## 脚本

| 命令 | 作用 |
|---|---|
| `npm run dev` | 开发服务器（启动前自动重建图标子集） |
| `npm run build` | 类型检查 + 构建（含 JS 体积硬预算，超了构建失败） |
| `npm run preview` | 预览 `dist/`（**不含** `/api` 代理，只能看静态页） |
| `npm run lint` / `lint:fix` | ESLint（`vue/no-v-html` 为 error） |
| `npm run format` / `format:check` | Prettier |
| `npm run i18n:check` | 中英语言包 key 对称校验 |
| `npm run test` / `test:watch` | Vitest 单元测试 |
| `npm run test:coverage` | 覆盖率（阈值 80%，只统计纯逻辑目录） |
| `npm run test:e2e` | Playwright 主链路 smoke（需后端在 8787） |
| `npm run icons:build` / `icons:report` | 重建图标子集 / 报告未使用与过期图标 |

## 目录职责

```
src/
├── api/           # 接口层：一个后端模块一个文件；request.ts 是唯一的 axios 实例
├── assets/
│   ├── styles/    # 样式入口与设计令牌（tokens.css 是唯一颜色来源）
│   ├── fonts/     # 图标字体源文件（见「图标」一节）
│   └── icons/
├── components/
│   ├── core/      # 基座组件 Art*（30 个），全站复用
│   └── *.vue      # 少量业务无关的独立组件
├── composables/   # use* 组合式函数（表格、表单弹窗、字典、ECharts…）
├── directives/    # v-auth 按钮权限
├── layouts/       # BasicLayout 及顶栏 / 侧栏 / 标签页
├── locales/       # zh-CN / en-US，按域分文件
├── pages/<插件>/<模块>/index.vue   # 与后端插件名一一对应
├── router/        # 静态路由 + 后端菜单动态注册 + 守卫
├── stores/        # Pinia（7 个：app/user/menu/setting/worktab/notice/exportTask）
├── types/         # 跨模块共享类型
└── utils/         # 纯函数（无 Vue 依赖，可脱框架单测）
```

**页面组件路径由后端菜单决定**：菜单里的 `component` 是 `cccms/user/index`，就对应
`src/pages/cccms/user/index.vue`（`router/index.ts` 用 `import.meta.glob` 注册）。

## 基座组件（`components/core`）

| 组件 | 用途 |
|---|---|
| `ArtTable` | 表格基座：列配置、列头筛选、搜索卡片、分页、回收站、列设置、虚拟滚动、窄屏分支 |
| `ArtFormDialog` | 表单弹窗（含校验、提交态、关闭确认） |
| `ArtStatusTag` | 状态标签（值 → 文案 + 颜色映射） |
| `ArtFileList` / `ArtUpload` | 附件列表与上传（含分片、秒传） |
| `ArtIcon` / `ArtIconPicker` | 图标（走 remixicon 子集） |
| `ArtRichEditor` | 富文本（tiptap，输出经 DOMPurify 白名单净化） |
| `ArtMemberDrawer` / `ArtNodePicker` | 成员选择、权限节点树选择 |
| `ArtDescriptions` / `ArtResult` / `ArtSplitView` / `ArtGauge` / `ArtCountUp` / `ArtEllipsis` / `ArtCopyable` / `ArtAvatarGroup` / `ArtContextMenu` / `ArtTour` | 展示类 |

新增页面优先复用，不要复制一份改。

## 图标

图标字体是**子集**（全量 `remixicon` 会带进 185 KB 无用字形，子集约 5.5 KB）。

| 文件 | 用途 | 能否删除 |
|---|---|---|
| `assets/fonts/remixicon-full.woff2` | 子集构建的**输入** | 不能，删了 `icons:build` 失败 |
| `assets/fonts/remixicon-catalog.json` | 图标名 → 码点的目录 | 不能 |
| `assets/styles/remixicon-subset.woff2` | 构建**产物**（入库，供不跑构建的环境直接用） | 不能 |
| `assets/styles/remixicon-subset.css` | 同上 | 不能 |

用法：`<i class="ri-add-line" />` 或 `<ArtIcon name="add-line" />`。

- 新增图标后**必须**重跑 `npm run icons:build`（`predev` / `prebuild` 会自动跑）；
- `npm run icons:report` 会列出"用了但没打进子集"和"打进子集但没人用"的图标；
- 升级 remixicon 版本：更新依赖 → 替换 `remixicon-full.woff2` 与 `catalog.json` → 重建子集 → 检查报告为空。

## 样式

样式加载顺序在 `main.ts` 里固定，**不要改**：

```
Tailwind（含 preflight）→ Element Plus → 覆盖层 element.css → 业务 app.css
```

- 颜色 / 圆角 / 阴影 / 间距令牌统一在 `assets/styles/tokens.css`；页面里禁止写 hex；
- 组件样式一律 `<style scoped>`；`!important` 只允许用于覆盖 Element Plus 内联优先级，且需注释原因；
- 主题（亮/暗）通过 `html.dark` + CSS 变量切换，不靠 JS 改行内样式。

## 状态管理

| store | 职责 | 是否账号级（登出要清） |
|---|---|---|
| `user` | 令牌、个人信息、权限集合 | ✅ |
| `menu` | 侧边栏树 + 动态路由来源 | ✅ |
| `notice` | 未读角标、轮询 | ✅ |
| `exportTask` | 导出任务轮询 | ✅ |
| `worktab` | 顶部标签页 | ✅ |
| `app` | 系统名/Logo/UI 默认值（后端下发） | ❌ |
| `setting` | 主题、布局、按钮尺寸（本地持久化） | ❌ |

**页面级数据不要放 store**：用 `useTable`（列表）或组件内 `ref`。
账号级 store 必须实现 `reset()`，并在 `router/index.ts` 的 `resetAfterLogout()` 里被调用。

## 接口层

`api/request.ts` 是唯一实例，已内置：

- `Authorization` 注入、`Accept-Language`、链路 ID（`X-Action-Id` / `X-Session-Id`）、`X-Client-Build`；
- 响应解包（`code === 0` 直接返回 `data`，否则弹 `message` 并 reject）；
- 401 只对"当前令牌"生效（旧令牌的 401 直接丢弃，避免多标签页互相踢下线）；
- 滑动续期（读 `X-Refresh-Token` 静默替换）；
- GET 重试 2 次（仅传输层失败 / 5xx）、GET 在途去重、blob 下载。

新增接口只写资源路径，**不要**自己拼 `/api` 或 `/v1`：

```ts
export function postList(params: Record<string, unknown>) {
  return http.get<PageResult>('/blog/post', params)   // ✅
  // http.get('/api/v1/blog/post')                    // ❌ 前缀由实例统一拼
}
```

## 路由与权限

- 静态路由：`login` / `panel` / `dashboard` / `profile` / `403` / `500` / `404`；
- 动态路由：登录后按后端菜单 `addRoute('layout', ...)` 注册，登出时移除；
- 守卫：未登录 → `/login?redirect=...`；无 `meta.node` 权限 → `/403`；
- 按钮级：`v-auth="'cccms:user:save'"`（仅显隐，真实拦截在后端）。

刷新的特殊性：首帧一定先落到 404 兜底（动态路由尚未注册），守卫注册完成后按 `path` 重新导航 ——
因此 404 / 403 页**不能**标 `meta.public`，403 页**不能**带 `meta.node`（否则自循环）。改动这一块前请先读
`router/index.ts` 的注释。

## 提交前

```bash
npm run format:check && npm run lint && npm run i18n:check && npm run test:coverage && npm run build
```

CI 会额外跑 `npm run test:e2e`（需要后端已启动并完成 `db-upgrade`）。
