# CCCMS 后端（Webman）

后台服务的代码主体：Webman 进程 + `plugin/cccms` 插件（框架级基础功能）。业务代码一律放在独立插件中。

安装与启动步骤见根目录 [README](../README.md)，Nginx 配置（含反代、SSE、静态缓存全文）见 [README 的「Nginx 部署」章节](../README.md#nginx-部署)。

## 目录职责

| 目录 | 内容 |
|------|------|
| `app/` | 仅进程定义（`process/Http.php`、`process/Monitor.php`），业务代码不放这里 |
| `config/` | 全局配置（进程、中间件、日志、Redis、静态文件） |
| `support/` | 启动引导 `bootstrap.php`、请求对象 `Request.php`（`support\` 命名空间下的类） |
| `tools/` | 一次性 / 钩子脚本：`vendor_patch.php`（composer post-autoload-dump）、`coverage-gate.php`、`env-lint.php` |
| `plugin/<插件>/` | 业务实现：`app/{controller,logic,model,service}` + `config/` + `db/` + `lang/` |
| `tests/` | 集成测试，入口 `php tests/run.php`（用例在 `tests/cases/`） |

## 常用命令

在 `server/` 目录下执行：

| 目的 | 命令 |
|------|------|
| 静态分析 | `composer analyse` |
| 代码风格检查 / 修复 | `composer cs:check` / `composer cs:fix` |
| 单元与集成测试 | `composer test`（库不可用时相关用例自动跳过） |
| 启动开发服务 | `php start.php start`（Linux/macOS）或 `windows.bat` |
| 初始化数据库 | `php webman cccms:db-upgrade` |
| 结构迁移（存量库） | `php webman cccms:db-migrate`（`--status` 看状态 / `--dry-run` 预演 / `--rollback` 回滚） |
| 补齐缺失的 CHECK 约束 | `php webman cccms:db-migrate --align`（幂等，存量库与 `schema.sql` 对齐） |
| 同步菜单 / 权限节点 / 表结构 / 缓存 | `php webman cccms:refresh` |
| 权限注解校验（只校验） | `php webman cccms:perm-scan` |

命令全量见根目录 README 的「常用命令」。

## 关键约定

- 业务代码一律放 `plugin/<插件>/`，`app/` 只保留进程定义。
- 控制器只做参数校验与响应组装，DB 操作收口在 `logic/`。
- 新增接口必须声明鉴权注解；新增写接口必须在 `FilterInput` 声明字段白名单。
- 数据权限读取由模型层注入，写侧越权判定显式写在 Logic 里。
- **菜单 / 权限节点是平台级配置**：`sys_menu` 不参与行级数据权限（`uk_node` 全局唯一），
  所有人共用一棵树；平台级节点（备份 / 升级 / 终端 / 生成器 / devops / 监控）只对超管下发，
  清单在 `support/PlatformNodes.php`。
- **档位可按表覆盖**：`sys_role.data_scope` 是基础档位，`sys_role.data_scope_map`
  （JSON，键为表名或 `前缀*`）可对单表覆盖，匹配顺序 精确 → 最长前缀 → `default` → 基础档位；
  多角色同键取最宽松。授权时每个值都会过 `GrantGuard`（不允许宽于自身）。
- **常驻进程的 tick 必须包 `TickGuard`**：库 / Redis 抖动时「跳过这一拍 + 节流告警」，
  不许让异常冒到事件循环（否则 Workerman 会反复重启进程、日志互相抢轮转）。

## 命名规则

两种风格**并存**，但各有固定适用范围，不要互相套用：

| 范围 | 风格 | 例子 | 约束来源 |
|------|------|------|----------|
| 目录 / 页面路径 / 菜单 `component` | kebab-case | `pages/cccms/data-rule/index.vue`、`component => 'cccms/data-rule/index'` | `router/index.ts` 用 `import.meta.glob` **精确匹配**，拼不上就静默不注册路由（表现为点菜单 404） |
| 权限节点 slug | snake_case | `cccms:data_rule:save` | `PermScanner::SLUG_PATTERN` 只允许 `[a-z0-9_]`，**连字符非法** |
| Vue 组件文件 / 组件名 | PascalCase | `ArtTable.vue`、`<ArtTable />` | — |
| 变量 / 函数 | camelCase | `buildRoutes`、`hasAuthOrChild` | 前端 ESLint + 后端 PSR-12 |
| 常量 | UPPER_SNAKE | `MAX_BYTES`、`SLUG_PATTERN` | — |
| 数据库表 / 字段 | snake_case + 插件前缀 | `sys_menu`、`sys_user` | `Config::get('thinkorm')` 的前缀 |

菜单 `component` 与页面路径必须一一对应，新增页面后建议先跑一遍：

```bash
cd frontend && npm run menu:check   # 期望输出：30 条全部存在
```

该检查已挂进 `prebuild`，构建时自动执行。

## 接口约定

管理端接口统一挂 `/v1`，路径按 REST 语义组织；`cccms:doctor` 的 route 组按这些规则校验
（`DoctorRouteTrait`），可以照 `routes/admin.php` 的 `/user` 样板写：

| 语义 | 路径 | 方法 |
|------|------|------|
| 集合 | `/v1/<资源>` | `GET` 列表 / `POST` 新建 |
| 条目 | `/v1/<资源>/{id}` | `GET` 详情 / `PUT` 全量更新 / `PATCH` 局部更新 / `DELETE` 删除 |
| 动作 | `/v1/<资源>/actions/{verb}` | 资源语义表达不了的操作（批量、重置密码等） |

- 资源段用小写 + 连字符（`delivery-links`）；动作型写成 `/actions/{verb}`，不要动词开头。
- 变量路由必须**最后**注册：FastRoute 不允许同方法的静态路由排在变量路由之后，否则启动直接失败。
- 破坏性变更才升大版本（`/v2`），新旧至少并行一个发布周期；新增可选字段不升版本。
- 行标识统一走 `Rest::id()`（路径 `{id}` → 请求体 → 查询串）；新增写接口在 `FilterInput` 声明字段白名单。

**单例资源**（"当前登录用户"这类没有 id 的资源）不套 `actions/`，路径就是资源本身：

| 语义 | 路径 | 方法 |
|------|------|------|
| 我的资料 | `/v1/profile` | `GET` 读 / `PATCH` 局部更新 |
| 我的登录设备 | `/v1/profile/sessions/{jti}` | `DELETE` 注销该设备 |

这样能区分"改我自己"和"改某个 id 的用户"，也不会退化成 `update` / `revoke` 这类动词路径。
例外是改密码：`password` 在门禁的动词表里，走 `POST /v1/profile/actions/change-password`。

少数路径**改造不了**，会长期留在 `rest-baseline.json` 里，属于"外部契约"而不是待办：

- `GET /v1/apidoc/detail` —— 主键是接口路径本身（形如 `GET /user`，含空格与斜杠），做不了路径段。

## 结构变更

- 改表结构：写 `plugin/<插件>/db/migrations/<时间戳>_<说明>.sql`，用 `-- @up` / `-- @down` 分段，跑 `db-migrate`。
- **不要改已应用的迁移文件**：`db-migrate --status` 会把它标成 `drifted`。要改就补一条新迁移。
- 新增 `CHECK` 约束：既写进 `schema.sql`（新库用），也要靠 `db-migrate --align`（存量库用），否则依赖约束的工具（`SchemaMeta` → OpenAPI 值域）在老库上静默失效。

## 测试

入口 `php tests/run.php`（零依赖，不引入 PHPUnit）。需要 MySQL / Redis 的集成用例在**库不可用时自动跳过**；
设 `CCCMS_TEST_REQUIRE_SERVICES=1` 后「跳过」升级为「失败」（CI 用，确保服务没起来时用例不会静默全绿）。

- 本地跑：`php tests/run.php [过滤词]` 只跑名字包含关键词的用例（如 `php tests/run.php Login`）；
  `.env` 里配好 `DB_*` / `REDIS_*` 连开发库即可，无需额外模板。
- **不要用生产库跑测试**：BackupTest 等用例会在库里建 `sys_itest_*` 隔离表、写 `sys_db_backup`，
  跑完会在 `finally` 清理（`seed` 前先 `DROP TABLE IF EXISTS`，避免中断残留导致后续用例失败），但仍是真实写入。
- **测试是单实例的**：入口会抢 `runtime/tests-run.lock`，已有一个进程在跑时直接拒绝启动（退出码 1）。
  多个套件共用固定标识（`user_id=99999`、`sys_itest_backup`），并发跑会互相 drop 表 / 删记录，
  症状是随机的「备份不存在」「备份记录应写入 file_path」「期望 2，实际 3」。真需要并行，让两边连不同的 `DB_DATABASE`。
- 测试连接不再读 `.env.test.example`：该模板已废弃，CI 直接 `cp .env.example .env` 后覆写一组测试值
  （见 `.github/workflows/ci.yml`，当前为 `DB_DATABASE=cccms_test` / `DB_USERNAME=root` / `DB_PASSWORD=root`
  / `APP_ENV=testing` / `CCCMS_TEST_REQUIRE_SERVICES=1`）。要改测试连接，改这份覆写数组即可。
