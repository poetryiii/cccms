<div align="center">

# CCCMS

**企业级中后台管理系统 · 快速开发框架**

插件化 · 注解驱动 · fail-closed · 数据权限深入模型层

[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.2-777bb4.svg)](https://www.php.net/)
[![Webman](https://img.shields.io/badge/Webman-2.x-22c55e.svg)](https://www.workerman.net/)
[![Vue](https://img.shields.io/badge/Vue-3.5-42b883.svg)](https://vuejs.org/)
[![Element Plus](https://img.shields.io/badge/Element%20Plus-2.x-409eff.svg)](https://element-plus.org/)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind%20CSS-4-38bdf8.svg)](https://tailwindcss.com/)
[![MySQL](https://img.shields.io/badge/MySQL-%3E%3D%208.0-4479a1.svg)](https://www.mysql.com/)

</div>

---

## 简介

CCCMS 是基于 **Webman 2.x（PHP 常驻内存框架）+ Vue 3** 的中后台管理系统，可直接作为企业级项目的起点或二次开发底座。

后端为插件化架构（`plugin/cccms` 为框架级基础功能，业务功能一律新建插件），前端为 Vue 3 + Vite + TypeScript + Element Plus + Tailwind CSS 4，内置 RBAC、数据权限、多租户、菜单与按钮权限、回收站、代码生成器、定时任务、多存储驱动等能力。

它不是「功能够多」的脚手架，而是**把安全默认值做对**的工程约定 —— 漏配的代价是「不可用」而不是「被越权」：

- **fail-closed 鉴权**：控制器未声明权限注解直接拒绝，而不是静默放行。
- **唯一声明机制**：鉴权只有一种写法 —— PHP 8 原生属性，命名参数。
- **数据权限下沉到模型层**：行级范围由全局查询作用域注入，字段级出参 / 入参由 `toArray()` 与 `ScopedQuery` 处理，不依赖开发者记忆。
- **可校验的约定**：`perm-scan` / `data-scope-check` / `data-rule-check` / `write-guard-check` 把「容易漏掉的正确做法」变成能拦住的检查。

> 本仓库为全新工程，不迁移、不兼容老 CCCMS（ThinkPHP 8 版本）数据。

---

## 能力一览

| 领域 | 内容 |
|------|------|
| 认证与权限 | 账号密码登录 + 图形验证码、JWT（默认 2h，滑动续期）、4 个权限注解、RBAC（角色继承）、按钮级 `v-auth` 与路由级守卫、登录失败账号 + IP 双维度限流、密码策略、密码找回（邮箱 / 短信）、我的登录设备 |
| 数据权限 | 角色 5 档范围 + `sys_data_rule` 行级 / 字段级规则、受控表登记、模型层自动生效、规则体检 |
| 多租户 | 单库共享表 + `tenant_id`，租户为最外层硬边界，超管显式切换 |
| 组织 | 部门（无限级、多部门）、岗位及关联授权 |
| 系统能力 | 菜单 / 权限节点自动生成、键值配置、数据字典、软删除回收站、附件（四驱动 + 分片上传 / 秒传）、定时任务（六段 Cron、重叠保护、失败重试）、通知公告（定向投放、已读回执）、代码生成器（表 → model/logic/controller/route/api/vue 六件套） |
| 日志与可观测 | 操作日志与登录日志同表、三层链路 ID（请求 / 操作 / 会话）、审计链防篡改校验、异步导出任务中心、前端异常上报（`/v1/client-error`）、`/healthz` 与 `/metrics` |
| 前端体验 | 动态路由、i18n（中英）、主题与设计 token、列头筛选 + 搜索卡片 + 筛选方案、大表格虚拟滚动、快捷导航与收藏、全局水印、富文本编辑器 |
| 工程化 | CI（后端语法检查与用例、前端 lint / 类型检查 / 单测）、`cccms:doctor` 统一体检、PHPStan、php-cs-fixer、Prettier / ESLint、i18n key 对称校验、体积硬预算、Conventional Commits 钩子 |

---

## 技术栈

| 层 | 技术 |
|----|------|
| 后端 | PHP >= 8.2、Webman 2.x、think-orm 4.x、MySQL >= 8.0、Redis >= 5.0 |
| 前端 | Vue 3.5、Vite 5、TypeScript 5、Element Plus 2、Tailwind CSS 4、Pinia、ECharts 6、RemixIcon |
| 鉴权 | JWT（HS256）+ Redis（验证码 / 限流 / 配置缓存 / 会话分界线） |
| 部署 | 原生启动（`php start.php`）+ Nginx 反代（配置见下文「Nginx 部署」） |
| 接口 | 管理端统一 `/v1` 前缀；对外集成端点（SPI 回调、扩展接口）不参与版本化（约定见 `server/README.md`） |

---

## 目录结构

```
cccms/
├── .github/       # CI 流水线、PR 模板、CODEOWNERS
├── .githooks/     # commit-msg / pre-push 钩子（git config core.hooksPath .githooks 后生效）
├── docs/          # 文档、接口契约、运维配置样例（见下方「文档」；历史稿在 docs/archive/）
├── server/        # 后端（Webman）
│   ├── app/       # 主应用（进程定义）
│   ├── config/    # 全局配置
│   ├── support/   # 启动引导、请求对象、第三方依赖补丁
│   ├── tests/     # 集成测试（php tests/run.php）
│   └── plugin/
│       ├── cccms/       # 框架级基础功能插件（核心）
│       └── (新增业务插件按同类方式放置)
└── frontend/      # 前端（Vue 3 + Vite + TS + Element Plus）
```

---

## 快速开始

### 环境要求

- PHP >= 8.2（推荐 8.3），扩展 `pdo`、`pdo_mysql`、`pcntl`；建议 `redis`、`event`
- MySQL >= 8.0.16（`CHECK` 约束与排序规则依赖该版本）、Redis >= 5.0、Node.js >= 18
- 浏览器：Chrome / Edge / Firefox >= 100，Safari >= 16.4（Tailwind CSS 4 依赖 `@property`，详见浏览器支持矩阵）

### 后端

```bash
cd server
composer install
cp .env.example .env           # 本地开发记得设 APP_DEBUG=true，并填 JWT_SECRET / DATA_ENCRYPT_KEY

# 建库（字符集 utf8mb4）后初始化表结构与种子数据（幂等，可重复执行）
php webman cccms:db-upgrade

# 同步菜单与按钮节点
php webman cccms:refresh

# 启动（默认 http://0.0.0.0:8787）
php start.php start            # Linux / macOS
php windows.php                # Windows（无定时任务进程）
```

### 前端

```bash
cd frontend
npm install
npm run dev      # http://localhost:5173，/api 由 Vite 代理到 8787
npm run build    # 产物 dist/
```

### 默认账号

| 账号 | 密码 |
|------|------|
| `admin` | `admin123` |

> **首登强制改密已在服务端生效**（`sys_user.must_change_password = 1`）：登录后除
> 「个人中心 / 改密 / 登出」外，其余接口一律返回 `403 / 20008`，改完密码才放行。
> 管理员重置他人密码后同样会重新置位。

---

## 安全设计要点

| # | 约束 | 原因 |
|---|------|------|
| 1 | 数据权限字段名与操作符必须白名单 | 规则条件会进 SQL where，需封死注入面 |
| 2 | `public/storage` 禁止解析 PHP | 同域上传目录可执行脚本 = 任意代码执行 |
| 3 | 上传按扩展名 + 魔数双重校验，危险类型硬拒绝 | 防止存储型 XSS（`svg` / `html` 等） |
| 4 | 令牌短 TTL（2h）+ 滑动续期 + `jti` 黑名单 | 缩短 XSS 一旦发生后的可用窗口 |
| 5 | Token 与用户状态强关联 | 每请求从 DB 重建用户上下文，禁用 / 删除用户立即 401 |
| 6 | 登录失败按账号 + IP 双维度限流，密码策略强制 | 避免撞库、且防止攻击者用错误密码锁死他人账号 |
| 7 | 角色继承防环 + 限深（≤ 5 层） | `parent_id` 成环会让权限解析死循环 |

---

## 文档

| 文档 | 说明 |
|------|------|
| [server/README.md](server/README.md) | 后端目录约定、配置项、常用命令 |
| [frontend/README.md](frontend/README.md) | 前端目录职责、基座组件、图标与样式约定 |
| [server/.env.example](server/.env.example) | 环境变量逐项说明与「配错会怎样」（含可选覆盖项） |

---

## 常用命令

```bash
php webman cccms:doctor               # 统一体检：严格类型 / 权限注解 / 数据权限 / 写入口白名单 / 环境 / 迁移
php webman cccms:db-upgrade           # 基线结构 + 迁移 + 种子数据（幂等，可重复执行）
php webman cccms:db-migrate           # 只跑待应用的结构迁移（--status / --rollback / --dry-run / --ack=plugin/name）
php webman cccms:refresh              # 同步菜单 / 权限节点 / 插件表结构 / 缓存（--scope=menu|perm|schema|cache）
php webman cccms:perm-scan            # 只校验 #[Permission] 注解，不写库（提交前门禁）
php webman cccms:data-scope-check     # 校验数据权限接入
php webman cccms:write-guard-check    # 校验写入口是否声明字段白名单
php webman cccms:apidoc:export        # 导出接口契约到 docs/openapi.json
php webman cccms:log-archive          # 按配置归档 / 清理操作日志（先 --dry-run）
php webman cccms:log-verify           # 校验审计日志链（防篡改）
composer test                         # 后端测试（库不可用时相关用例自动跳过）
```

前端：

```bash
cd frontend
npm run lint           # ESLint
npm run format:check   # Prettier 格式校验
npm run i18n:check     # 中英语言包 key 对称校验
npm run test           # Vitest
npm run test:e2e       # Playwright smoke（需后端已启动并完成 db-upgrade）
npm run build          # vue-tsc --noEmit + vite build（含 JS 体积硬预算）
```

---

## 贡献

分支模型、提交规范、新增接口/表的完整步骤见 `server/README.md` 与 `.githooks/`（commit-msg / pre-push 钩子）。
提交前一条命令即可自检：

```bash
cd server && php webman cccms:doctor
```

安装钩子后（`git config core.hooksPath .githooks`），push 前会自动跑同一套门禁；
CI（`.github/workflows/ci.yml`）会再跑一遍后端语法检查与用例、前端 lint / 类型检查 / 单测。

---

## 开源协议

本项目基于 [MIT License](LICENSE) 开源。

## 致谢

- [Webman](https://www.workerman.net/) —— 高性能 PHP 常驻内存框架
- [think-orm](https://github.com/top-think/think-orm) —— 强大的 ORM
- [Element Plus](https://element-plus.org/) —— 优秀的 Vue 3 组件库
- [Vue.js](https://vuejs.org/) / [Vite](https://vitejs.dev/) / [Tailwind CSS](https://tailwindcss.com/) —— 现代前端工具链

---

## 附录：Nginx 配置

```nginx
# 根路径进前端（前端是 hash 路由，不需要 try_files 回退）
location = / {
    return 302 /dist/index.html;
}

# 1) API：剥掉 /api 前缀（末尾的 "/" 是关键）
location ^~ /api/ {
    proxy_pass http://127.0.0.1:8797/;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 300s;
    proxy_send_timeout 300s;
    client_max_body_size 512m;
}

# 2) SSE：独立端口，注意保留 /stream
location = /sse/stream {
    access_log off;
    proxy_pass http://127.0.0.1:8798/stream;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Connection '';
    proxy_buffering off;
    proxy_cache off;
    proxy_read_timeout 1h;
    proxy_send_timeout 1h;
}

# 3) 健康检查（可选，方便面板/监控探活）
location = /ping {
    proxy_pass http://127.0.0.1:8797/ping;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# 4) 附件：public/storage 直接由 Nginx 发，禁止解析脚本
location ^~ /storage/ {
    location ~ \.php$ { deny all; }
    expires 7d;
}

# 5) 缓存策略：带 hash 的产物长缓存，入口必须协商
location ^~ /dist/assets/ {
    add_header Cache-Control "public, max-age=31536000, immutable";
}
location = /dist/index.html {
    add_header Cache-Control "no-cache, no-store, must-revalidate";
}
location = /version.json {
    add_header Cache-Control "no-store";
}
```
