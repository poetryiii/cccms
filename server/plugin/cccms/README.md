# CCCMS 插件

Webman 2 的后台基座插件：RBAC、多租户、数据权限、审计链、附件、队列/定时任务、备份/升级、代码生成、链路追踪与指标。

上游项目只要按本文件初始化，就能直接复用这些能力；新增业务插件时按「§5 新增模块清单」逐项登记，否则 `cccms:doctor` 会拦下。

---

## 1. 兼容矩阵与部署硬约束

| 项 | 要求 |
|---|---|
| PHP | >= 8.2（只读属性、枚举、`str_starts_with`） |
| MySQL | >= 8.0.16（`CHECK` 约束、`utf8mb4_0900_ai_ci`、表达式默认值） |
| Redis | 必需（会话、限流、幂等、缓存）；不可用时系统会**降级**而不是拒绝服务，见 §6 |
| 扩展 | `pdo_mysql`、`redis`、`curl`、`openssl`、`mbstring`、`zip`；上传大文件需 `fileinfo` |
| 协程 | 可选（`Workerman\Coroutine\Context` 存在时自动启用协程隔离，见 `ExecutionContext`） |

部署前必须确认（逐条都是真实事故来源）：

1. **Nginx 必须禁止解析 `public/storage` 下的脚本**。上传白名单挡住了 `.php`，但漏配 + 历史脏文件 = 直接 RCE。配置见根目录 README 的「Nginx 部署」（`location ^~ /storage/` 内嵌 `location ~ \.php$ { deny all; }`）。
2. **SSE 必须 `proxy_buffering off`**，否则在线推送/进度条会攒在 Nginx 里。配置见根目录 README 的「Nginx 部署」（`location = /sse/stream`）。
3. **`AUDIT_SIGNING_KEY` 必须在环境变量里配置且不入库、不进 Git**。没有它审计链会降级为普通插入，`cccms:log-anchor` 也会拒绝签名。轮换密钥会让历史链无法校验，需先全量归档。
4. **`/metrics` 只允许监控系统 IP 访问**：它是平台级聚合端点，不带租户身份。
5. **生产数据库账号禁止 `root`**（`doctor --only=env` 会告警），按最小权限授权。
6. `runtime/anchors/` 必须**同步到库外**（独立主机 / 只追加对象存储），否则锚点防不住拿下整机的攻击者。
7. `upload.chunk_max_size` 默认 2048MB；分片是流式上传，但请按磁盘与带宽设定实际值。

## 2. 初始化

```bash
# 1. 配置 .env（数据库、Redis、AUDIT_SIGNING_KEY、OTEL_* 按需）
cp server/.env.example server/.env

# 2. 建表 + 种子 + 结构迁移（幂等，可重复跑）
php webman cccms:db-upgrade

# 3. 全量体检：任一项 error 都不算部署完成
php webman cccms:doctor

# 4. 生成首日审计锚点并把它同步到库外
php webman cccms:log-anchor

# 5. 回归
php tests/run.php
```

`cccms:doctor` 的分组：`strict`（严格类型）、`perm`（权限注解 / i18n）、`scope`（数据权限与租户直查）、`guard`（写侧护栏）、`fields`（敏感列）、`layer`（分层）、`route`（REST 命名）、`env`（部署环境）、`migrate`（迁移一致性）、`platform`（平台节点授权）、`tenant`（租户表登记）、`schema`（线上结构漂移）。
CI 里跑 `php webman cccms:doctor --json` 即可作为唯一门禁。

## 3. 目录结构

```
config/        路由、中间件链、鉴权白名单、限流、追踪、数据权限、REST 基线
app/controller 只做参数校验 + 调 logic；禁止出现 Db::
app/logic      业务与事务；唯一允许组合多表写的地方
app/model      模型；默认参与数据权限（`$dataScope = false` 可退出）
app/middleware 鉴权 / 限流 / 幂等 / 审计 / CSRF / 追踪
app/job       队列处理器（实现 JobHandler）
support/      可复用基础设施（详见各类注释）
command/      CLI 命令与 command/task/ 定时任务
process/      常驻进程：Queue / Crontab / Sse / Websocket
db/           schema.sql（单源）、seed.sql、migrations/
lang/         zh-CN / en-US
```

## 4. 数据权限契约（最重要的一节）

- **唯一判据是 `DataScope`**：超管（`isSuperAdmin()`）看全部；其余人按角色档位（`data_scope`）+ 部门 / 自定义规则收敛。没有第二套「租户」边界。
- **请求内身份**：`$request->user`（`UserContext`）→ `DataScope::currentUser()`。模型查询由 `BaseModel` 的全局作用域自动补条件。
- **离开请求的执行体**必须显式带身份（否则等于「无身份」，按最小可见面处理）：
  - 队列：`JobQueue::push()` 自动注入 `_user_id`，`process/Queue.php` 消费时据此重建；
  - 定时任务：`CrontabRunner` 按任务创建人重建；
  - 异步导出：`sys_export_task.create_by` 快照；
  - CLI：无身份 = 全量（只允许平台级维护任务使用）。
- **直查 SQL**：绕过模型就必须在文件头写 `@data-scope-ignore` 并说明聚合口径（`MetricsHttpTrait` 是范例）；否则 `cccms:doctor` 的 `data_scope` 分组会报。
- **写侧护栏**：`withoutGlobalScope()` 解除行级过滤（唯一性 / 存在性校验用）；需要全局放开的用 `withoutAllScopes(string $reason)`，理由为空即抛异常。
- **平台级节点**：以 `support/PlatformNodes.php::PREFIXES` 为唯一清单（备份 / 升级 / 终端 / 生成器 / devops / 监控）。四处共用：菜单隐藏、`GrantGuard` 授权护栏、`CheckAuth` 执行闸、`doctor --only=platform`。新增平台级模块只改这一处。
- **高危定时任务**：实现 `CrontabPlatformTask` 空标记接口，非超管既看不到也保存不了（`CrontabLogic::targets()` / `assertValid()` 双重判定）。
- `cccms:crontab` 与 `cccms:online` **刻意不设为平台级**：前者由 `CrontabPlatformTask` 挡住危险目标，后者按会话归属过滤。

## 5. 新增一个业务模块要改的地方

1. `db/schema.sql` 加表；受控表默认参与 `DataScope`，确需退出（日志 / 关联表等）在 `config/data_scope.php` 里写明理由。
2. 需要 `CHECK` / 唯一键时，**同 PR** 抬 `@schema-baseline` 或写 `db/migrations/`（`doctor --only=schema,migrate`）。
3. `app/model/` 加模型；在 `db/menu.php` 加菜单/按钮节点。
4. `config/routes/admin.php` 加 REST 路由；控制器方法加 `#[Permission]` 与 `#[Restrict]`（字段白名单 + 方法）。
5. `lang/zh-CN/menu.php` 与 `lang/en-US/menu.php` 补节点标题；其它文案补对应模块语言文件（缺一条 `doctor --only=perm` 就报错）。
6. 敏感列登记到 `SensitiveColumns::registry()`；写多表的逻辑用 `Db::transaction()`；最后跑 `cccms:doctor` + `tests/run.php`。

## 6. 降级策略（依赖故障时的行为）

所有降级都经 `support/Degradation::mark()` 计数，并在 `/metrics` 暴露 `cccms_degraded_total{component=...}`，日志通道 `degrade`（60 秒节流）。

| 组件 | 依赖 | 失败时行为 | 是否影响业务 | 兜底 |
|---|---|---|---|---|
| `token_blacklist` | Redis | 读侧按「未撤销」放行 | 是（登出/踢人可能失效） | 高危动作改用 `revokeOrFail()` / `revokeUserOrFail()` 返回 503，绝不谎报成功 |
| `session_guard` | Redis | 维护模式不踢人 | 是 | 日志 + 计数，`/healthz` 可观测 |
| `rate_limit` | Redis | 放行（fail-open） | 是 | 计数器 + 日志 |
| `idempotency` | Redis | 退化为不幂等 | 是（可能重复执行） | 业务已成功后缓存写失败**不冒泡**，避免前端重试造成二次写入 |
| `file_dedup` | Redis | 不串行化查重 | 可能偶发重复行 | 30s 锁 TTL 自动释放 |
| `sys_config` | Redis | 退化为查库 | 否 | TTL 300s |
| `queue` 心跳 | Redis | 指标缺一段 | 否 | 作业事实源是 `sys_job` 表 |
| `tracing` | Collector | 丢弃 span | 否 | `trace_id` 仍写入日志 |
| `storage` | 对象存储 | 抛 `STORAGE_ERROR` | 是 | 不静默吞异常 |
| `export` | 数据库 / 身份 | 任务标记失败 | 是 | `reconcile()` + 失败可重试 |

原则：**降级必须可观测**。新增任何 `catch (Throwable)` 静默放行时，都要补一行 `Degradation::mark()`。

## 7. 常用命令

| 命令 | 用途 |
|---|---|
| `cccms:doctor [--only=分组] [--json]` | 全量体检 / CI 门禁 |
| `cccms:db-upgrade` | 建表 + 种子 + 结构迁移（幂等） |
| `cccms:db-migrate --status` | 迁移执行状态 |
| `cccms:log-verify [--anchors] [--from] [--to]` | 校验审计链（可选库外锚点） |
| `cccms:log-anchor [--verify]` | 生成 / 校验当日库外锚点 |
| `cccms:perm-scan` / `cccms:data-scope-check` / `cccms:write-guard-check` | 单项门禁（`doctor` 已编排，排障时用） |
| `cccms:make-plugin` | 生成新插件骨架（按 §5 检查） |

## 8. 测试与 CI

```bash
php tools/lint-php.php                 # 全量 PHP 语法
php webman cccms:doctor --json        # 结构 / 权限 / 租户 / 分层 / 漂移
php tests/run.php                     # 全部用例（需要 MySQL + Redis）
php tests/run.php "关键字"             # 只跑名字命中的用例
```

`tests/cases/` 里有跨租户、审计脱敏、幂等、备份还原、数据权限、平台节点等回归用例。
测试会**写真实开发库**（自建 `sys_itest_*` 临时表），因此 CI 应使用独立数据库；用例自带同名前缀清理，不依赖执行顺序。

## 9. 已知约束 / 评审时不要"顺手改掉"

- `sys_user.username` 保持全局唯一（登录无租户选择器），详见 `docs/数据库设计.md` §3。
- 附件去重不用数据库唯一键（软删除语义），详见 `docs/数据库设计.md` §7。
- 审计链、`/metrics`、定时任务调度进程是**平台级跨租户**执行体，`DataScopeChecker` 用 `@data-scope-ignore <理由>` 显式豁免；新增豁免必须在文件头写清理由。
- 其它业务插件里带 `tenant_id` 但未登记的表，`doctor` 会持续告警（启用多租户前必须逐表决策：开隔离或显式豁免）。
