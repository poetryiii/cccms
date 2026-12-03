<?php

declare(strict_types=1);

/*
 * 管理端路由表（全部挂在 /v1 下，由 config/route.php 的 Route::group 引入）。
 *
 * 为什么单独成文件：路由表与「版本前缀 / 探针端点」分开，改接口时只动这一份，
 * 不会误改到基础设施探针；也让 `cccms:apidoc` 的扫描范围一目了然。
 */

use plugin\cccms\app\controller\ApprovalController;
use plugin\cccms\app\controller\ApiKeyController;
use plugin\cccms\app\controller\AuthController;
use plugin\cccms\app\controller\BackupController;
use plugin\cccms\app\controller\ClientErrorController;
use plugin\cccms\app\controller\ConfigController;
use plugin\cccms\app\controller\CrontabController;
use plugin\cccms\app\controller\DashboardController;
use plugin\cccms\app\controller\DataRuleController;
use plugin\cccms\app\controller\DataScopeTableController;
use plugin\cccms\app\controller\DeptController;
use plugin\cccms\app\controller\DictController;
use plugin\cccms\app\controller\ChangeLogController;
use plugin\cccms\app\controller\ExportController;
use plugin\cccms\app\controller\ImportController;
use plugin\cccms\app\controller\FileController;
use plugin\cccms\app\controller\GeneratorController;
use plugin\cccms\app\controller\JobController;
use plugin\cccms\app\controller\LogController;
use plugin\cccms\app\controller\MaintenanceController;
use plugin\cccms\app\controller\MenuController;
use plugin\cccms\app\controller\MonitorController;
use plugin\cccms\app\controller\NoticeController;
use plugin\cccms\app\controller\ObservabilityController;
use plugin\cccms\app\controller\OnlineController;
use plugin\cccms\app\controller\OpenApiController;
use plugin\cccms\app\controller\PostController;
use plugin\cccms\app\controller\ProfileController;
use plugin\cccms\app\controller\RecycleController;
use plugin\cccms\app\controller\RoleController;
use plugin\cccms\app\controller\RoleScopeController;
use plugin\cccms\app\controller\TerminalController;
use plugin\cccms\app\controller\TrackController;
use plugin\cccms\app\controller\UpgradeController;
use plugin\cccms\app\controller\UserController;
use Webman\Route;

// ---- 认证 ----
Route::post('/auth/login', [AuthController::class, 'login']);
Route::get('/auth/captcha', [AuthController::class, 'captcha']);
// 找回密码（匿名）：发送验证码 / 用验证码重置
// 忘记密码（未登录）：发码 → 重置是一对动作，统一收口到 actions，别把两条拆到两个命名空间
Route::post('/auth/actions/send-reset-code', [AuthController::class, 'sendResetCode']);
Route::post('/auth/actions/reset-password', [AuthController::class, 'resetPassword']);
Route::get('/auth/me', [AuthController::class, 'me']);
// 会话恢复（匿名）：刷新页面后用 HttpOnly Cookie 换回内存令牌（utils/auth.ts restoreSession）
Route::get('/auth/session', [AuthController::class, 'session']);
// 实时通道票据：SSE / WebSocket 握手用（120 秒、scope=realtime，不能调 REST）
Route::get('/auth/realtime-ticket', [AuthController::class, 'realtimeTicket']);
Route::post('/auth/logout', [AuthController::class, 'logout']);

// ---- 个人中心（登录即可；前端是静态路由，不进左侧菜单） ----
Route::get('/profile', [ProfileController::class, 'index']);
// 「当前登录用户」是**单例资源**：没有 id，改它就是改 /profile 本身。
// 只收 PATCH：每次提交的只是表单里那几个字段，不是整体替换。
Route::patch('/profile', [ProfileController::class, 'update']);
// 改密码走 actions：门禁把 `password` 当动词（与 /auth/actions/reset-password 同一口径），
// 且本控制器的 totp/setup|enable|disable 已经就是这个形状，不为了这一条另开例外。
Route::post('/profile/actions/change-password', [ProfileController::class, 'password']);
// 我的登录设备（自助查看 / 注销自己的会话）
Route::get('/profile/sessions', [ProfileController::class, 'sessions']);
// 注销某台设备 = 删掉那条会话（jti 是 32 位十六进制，可安全做路径段）
Route::delete('/profile/sessions/{jti}', [ProfileController::class, 'revokeSession']);
Route::get('/profile/totp', [ProfileController::class, 'totp']);
Route::post('/profile/totp/actions/setup', [ProfileController::class, 'totpSetup']);
Route::post('/profile/totp/actions/enable', [ProfileController::class, 'totpEnable']);
Route::post('/profile/totp/actions/disable', [ProfileController::class, 'totpDisable']);
Route::get('/profile/apikeys', [ApiKeyController::class, 'index']);
Route::post('/profile/apikeys', [ApiKeyController::class, 'save']);
Route::post('/profile/apikeys/actions/toggle', [ApiKeyController::class, 'toggle']);
// 资源条目放最后：FastRoute 不允许同方法的静态路由注册在变量路由之后
Route::delete('/profile/apikeys/{id}', [ApiKeyController::class, 'delete']);

// ---- 工作台 ----
Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

// ---- 用户（REST 样板模块）----
//
// 规则（见 server/README.md 的「接口约定」）：
//   集合 `/user`        GET 列表 / POST 新建
//   条目 `/user/{id}`   GET 详情 / PUT 全量更新 / PATCH 局部更新 / DELETE 删除
//   动作 `/user/actions/{verb}`  无法用资源语义表达的操作（批量、重置密码等）
//
// 注意顺序：FastRoute **不允许**同方法的静态路由注册在变量路由之后
// （`Static route "/v1/user/read" is shadowed by ... "/v1/user/([^/]+)"` 直接启动失败），
// 所以所有静态段先注册，`{id}` 形态统一放最后。
Route::get('/user', [UserController::class, 'index']);
Route::post('/user', [UserController::class, 'save']);
Route::post('/user/actions/batch-status', [UserController::class, 'batchStatus']);
Route::post('/user/actions/batch-delete', [UserController::class, 'batchDelete']);
Route::post('/user/actions/batch-assign', [UserController::class, 'batchAssign']);
Route::post('/user/actions/reset-password', [UserController::class, 'resetPassword']);
// 一键回收：清空某人的直接角色（离职 / 调岗；逐条解绑容易漏）
Route::post('/user/actions/revoke-roles', [UserController::class, 'revokeRoles']);

// 资源条目：必须最后注册
Route::get('/user/{id}', [UserController::class, 'read']);
// 子资源：这个人的权限从哪来（三个段，与上面两段的 /user/{id} 不冲突）
Route::get('/user/{id}/permissions', [UserController::class, 'permissions']);
Route::put('/user/{id}', [UserController::class, 'update']);
Route::patch('/user/{id}', [UserController::class, 'update']);
Route::delete('/user/{id}', [UserController::class, 'delete']);

// ---- 审批中心（REST，从第一版就按规范写）----
Route::get('/approval', [ApprovalController::class, 'index']);
Route::post('/approval', [ApprovalController::class, 'submit']);
Route::post('/approval/actions/approve', [ApprovalController::class, 'approve']);
Route::post('/approval/actions/reject', [ApprovalController::class, 'reject']);
Route::post('/approval/actions/revoke', [ApprovalController::class, 'revoke']);
Route::get('/approval/{id}', [ApprovalController::class, 'read']);

// ---- 角色（REST：集合 /role、条目 /role/{id}、动作 /role/actions/{verb}）----
Route::get('/role', [RoleController::class, 'index']);
Route::get('/role/tree', [RoleController::class, 'tree']);
Route::post('/role', [RoleController::class, 'save']);
// 复制角色是动作（源角色、新名字、是否另存为模板都在请求体里）
Route::post('/role/actions/copy', [RoleController::class, 'copy']);
// 两个角色的权限差异（只读对比；静态路径，必须排在 /role/{id} 之前）
Route::get('/role/compare', [RoleController::class, 'compare']);
// 角色 → 业务资源授权（具体资源由各业务插件登记）
Route::get('/role/resources', [RoleController::class, 'resourceIndex']);
// 集合上的 POST = 整体替换授权（与 GET /role/resources 配对，路径里不再带动词）
Route::post('/role/resources', [RoleController::class, 'resourceSave']);
// 角色成员：增量增删（不复用 batchAssign —— 那是整体替换，会清掉成员原有的其它角色）。
// 目标角色与成员 id 都在请求体（`{id, ids}`），同 dept，收口到 `/actions/{verb}`。
Route::get('/role/users', [RoleController::class, 'users']);
Route::get('/role/users/candidates', [RoleController::class, 'userCandidates']);
Route::post('/role/actions/add-users', [RoleController::class, 'addUsers']);
Route::post('/role/actions/remove-users', [RoleController::class, 'removeUsers']);

// 子资源：某角色的授权变更流水（三段路径，与两段的 /role/{id} 不冲突）
Route::get('/role/{id}/logs', [RoleController::class, 'grantLogs']);

// ---- 作用域授权（用户 × 角色 × 部门，可带有效期） ----
// 与「用户分配角色」分开：那边是拥有哪些角色，这边是这些角色在哪些部门生效。
// 授予是写操作（带有效期），收回也是动作，均在请求体里指定对象。
Route::get('/role/scopes', [RoleScopeController::class, 'index']);
Route::post('/role/scopes', [RoleScopeController::class, 'grant']);
Route::post('/role/scopes/actions/revoke', [RoleScopeController::class, 'revoke']);

// 资源条目：必须最后注册（FastRoute 不允许静态路由排在变量路由之后）
Route::get('/role/{id}', [RoleController::class, 'read']);
Route::put('/role/{id}', [RoleController::class, 'update']);
Route::patch('/role/{id}', [RoleController::class, 'update']);
Route::delete('/role/{id}', [RoleController::class, 'delete']);

// ---- 菜单 ----
Route::get('/menu/tree', [MenuController::class, 'tree']);
Route::get('/menu/user-tree', [MenuController::class, 'userTree']);
// 声明漂移检查：菜单 / 按钮节点与 db/menu.php、#[Permission] 注解是否一致
Route::get('/menu/drift', [MenuController::class, 'drift']);
Route::post('/menu', [MenuController::class, 'save']);

// 资源条目：必须最后注册
Route::put('/menu/{id}', [MenuController::class, 'update']);
Route::patch('/menu/{id}', [MenuController::class, 'update']);
Route::delete('/menu/{id}', [MenuController::class, 'delete']);

// ---- 部门（REST：集合 /dept、条目 /dept/{id}；列表是树，走 /dept/tree）----
Route::get('/dept/tree', [DeptController::class, 'tree']);
Route::post('/dept', [DeptController::class, 'save']);

// 部门成员：增量增删（同角色的原因）。
// 目标部门与成员 id 都在请求体（`{id, ids}`）里，且要按人做权限校验后批量处理 ——
// 资源语义（`/dept/{id}/users`）表达不了，收口到 `/actions/{verb}`。
Route::get('/dept/users', [DeptController::class, 'users']);
Route::get('/dept/users/candidates', [DeptController::class, 'userCandidates']);
Route::post('/dept/actions/add-users', [DeptController::class, 'addUsers']);
Route::post('/dept/actions/remove-users', [DeptController::class, 'removeUsers']);

// 资源条目：必须最后注册
Route::put('/dept/{id}', [DeptController::class, 'update']);
Route::delete('/dept/{id}', [DeptController::class, 'delete']);

// ---- 岗位（REST：集合 /post、条目 /post/{id}、动作 /post/actions/{verb}）----
Route::get('/post', [PostController::class, 'index']);
Route::post('/post', [PostController::class, 'save']);
// 批量操作（下挂用户的岗位、越权行自动跳过并在响应里回报）
Route::post('/post/actions/batch-status', [PostController::class, 'batchStatus']);
Route::post('/post/actions/batch-delete', [PostController::class, 'batchDelete']);

// 资源条目：必须最后注册
Route::put('/post/{id}', [PostController::class, 'update']);
Route::delete('/post/{id}', [PostController::class, 'delete']);

// ---- 字典（REST：集合 /dict、条目 /dict/{id}、动作 /dict/actions/{verb}）----
// 字典数据是字典类型的**子资源**：集合 /dict/data、条目 /dict/data/{id}。
// 分类同理：集合 /dict/category、条目 /dict/category/{id}。
Route::get('/dict', [DictController::class, 'index']);
Route::post('/dict', [DictController::class, 'save']);
// 批量操作（不可见 / 已删除的 id 自动跳过并在响应里回报）
Route::post('/dict/actions/batch-status', [DictController::class, 'batchStatus']);
Route::post('/dict/actions/batch-delete', [DictController::class, 'batchDelete']);

// 字典数据（子资源）
Route::get('/dict/data', [DictController::class, 'data']);
Route::post('/dict/data', [DictController::class, 'saveData']);
Route::post('/dict/data/actions/batch-status', [DictController::class, 'batchStatusData']);
Route::post('/dict/data/actions/batch-delete', [DictController::class, 'batchDeleteData']);

// 字典分类（子资源，与附件分类同构）
Route::get('/dict/category', [DictController::class, 'category']);
Route::post('/dict/category', [DictController::class, 'categorySave']);

// 资源条目：必须最后注册
Route::put('/dict/data/{id}', [DictController::class, 'updateData']);
Route::delete('/dict/data/{id}', [DictController::class, 'deleteData']);
Route::put('/dict/category/{id}', [DictController::class, 'categoryUpdate']);
Route::delete('/dict/category/{id}', [DictController::class, 'categoryDelete']);
Route::put('/dict/{id}', [DictController::class, 'update']);
Route::delete('/dict/{id}', [DictController::class, 'delete']);

// ---- 配置 ----
Route::get('/config', [ConfigController::class, 'index']);
// 前端初始化 / 登录页需要的公开配置（品牌信息 + UI 默认值）
Route::get('/config/ui', [ConfigController::class, 'ui']);
// 配置是**单例资源**（键值集合）：前端只提交改动过的键，所以是 PATCH 而不是整体 PUT
Route::patch('/config', [ConfigController::class, 'save']);
// 回滚上一版是动作，放 /actions/{verb}
Route::post('/config/actions/rollback', [ConfigController::class, 'rollback']);

// ---- 系统维护（顶栏「同步 / 清理缓存」，等价于 menu-sync + perm-scan + 清缓存） ----
Route::post('/system/refresh', [MaintenanceController::class, 'refresh']);

// ---- 数据权限规则（REST：集合 /data-rule、条目 /data-rule/{id}）----
Route::get('/data-rule', [DataRuleController::class, 'index']);
Route::get('/data-rule/options', [DataRuleController::class, 'options']);
Route::get('/data-rule/users', [DataRuleController::class, 'users']);
Route::post('/data-rule', [DataRuleController::class, 'save']);
// 受控表（哪些表可以配数据权限）—— 规则的子资源：集合 /data-rule/table、条目 /data-rule/table/{id}
Route::get('/data-rule/table', [DataScopeTableController::class, 'index']);
Route::post('/data-rule/table', [DataScopeTableController::class, 'save']);

// 资源条目：必须最后注册
Route::put('/data-rule/table/{id}', [DataScopeTableController::class, 'update']);
Route::delete('/data-rule/table/{id}', [DataScopeTableController::class, 'delete']);
Route::put('/data-rule/{id}', [DataRuleController::class, 'update']);
Route::delete('/data-rule/{id}', [DataRuleController::class, 'delete']);

// ---- 回收站（列表走各模块自己的接口 + trashed=1，这里只有写操作）----
// 回收站的还原与彻底删除都是动作（type + ids 在请求体里，跨表批量）
Route::post('/recycle/actions/restore', [RecycleController::class, 'restore']);
Route::post('/recycle/actions/delete', [RecycleController::class, 'delete']);

// ---- 日志（REST：集合 /log、条目 /log/{id}、动作 /log/actions/{verb}）----
Route::get('/log', [LogController::class, 'index']);
// 导出是动作（按当前筛选异步生成 CSV）；`/export` 结尾照旧命中重接口限流
Route::get('/log/actions/export', [LogController::class, 'export']);
// 导出任务中心（P2-7）：本人的异步导出任务列表 + 归档文件下载 + 失败重试
Route::get('/export/task/list', [ExportController::class, 'list']);
Route::get('/export/task/download', [ExportController::class, 'download']);
// 重试用原参数重新入队，是写操作，故用 POST
Route::post('/export/task/retry', [ExportController::class, 'retry']);

// ---- 统一导入（模板 / 校验 / 执行 / 状态 / 结果）----
// 四段式：模板下载 → 上传校验拿令牌 → 带令牌投递作业 → 轮询状态并下载行级报告。
// 校验与执行都必带文件/令牌，故用 POST；模板与结果下载是纯读，用 GET。
Route::get('/import/actions/template', [ImportController::class, 'template']);
Route::post('/import/actions/validate', [ImportController::class, 'validate']);
Route::post('/import/actions/execute', [ImportController::class, 'execute']);
Route::get('/import/task/status', [ImportController::class, 'status']);
Route::get('/import/task/download', [ImportController::class, 'download']);

// 请求级：按 trace_id 查单条（报错定位）
Route::get('/log/trace', [LogController::class, 'trace']);
// 操作级：按 action_id 查一次操作的全部请求（链路视图）
Route::get('/log/action', [LogController::class, 'action']);
// 会话级：按 session_id 查一次页面会话的轨迹（审计，游标分页）
Route::get('/log/session', [LogController::class, 'session']);
// 登录安全分析（失败趋势 / TOP 用户名 / TOP IP / 异地登录）
Route::get('/log/login/analysis', [LogController::class, 'loginAnalysis']);
// 设备 / 风险分析（设备交换 / 跨国跳跃 / 机房代理出口）
Route::get('/log/device/analysis', [LogController::class, 'deviceAnalysis']);
// 批量删除是动作（ids 在请求体里）
Route::post('/log/actions/batch-delete', [LogController::class, 'delete']);

// ---- 变更事实：按资源看时间线（改前 / 改后）----
// 与 `/log` 的分工是这一条的主轴：那边答「谁点了什么」，这边答「这条数据被改成了什么」。
// 只读接口：历史由业务写操作里的 `ChangeLog::record()` 落，这里不产生任何写入。
Route::get('/change-log', [ChangeLogController::class, 'timeline']);

// 资源条目：必须最后注册。
// ⚠️ `/log/trace`、`/log/action`、`/log/session` 也是两段路径，注册顺序晚了就会被 {id} 吃掉。
Route::get('/log/{id}', [LogController::class, 'detail']);

// ---- 业务埋点（菜单访问 / 关键按钮 / 前端异常率）----
// 上报是登录即可调用的动作型接口（不需要权限节点），统计挂在操作日志菜单下
Route::post('/track', [TrackController::class, 'record']);
Route::get('/track/stats', [TrackController::class, 'stats']);

// ---- 在线用户（Redis 会话索引 + 强制下线） ----
Route::get('/online', [OnlineController::class, 'index']);
Route::post('/online/kick', [OnlineController::class, 'kick']);
Route::post('/online/kick-user', [OnlineController::class, 'kickUser']);

// ---- 接口监控（聚合数据与 /metrics 同源，见 MonitorLogic 注释） ----
Route::get('/monitor', [MonitorController::class, 'index']);
Route::get('/monitor/paths', [MonitorController::class, 'paths']);
Route::get('/monitor/trend', [MonitorController::class, 'trend']);
// 服务器资源（F6）：CPU / 负载 / 内存 / 磁盘 / 进程 / Redis / MySQL
Route::get('/monitor/server', [MonitorController::class, 'server']);

// ---- 接口文档（路由表 + 权限注解自动生成，见 support/OpenApi.php） ----
Route::get('/apidoc', [OpenApiController::class, 'index']);
// 详情主键是**接口路径本身**（形如 `GET /user`，含空格和斜杠），没法做路径段，
// 所以保留查询串形式。它是 baseline 里的**永久例外**，不是待改造项。
Route::get('/apidoc/detail', [OpenApiController::class, 'detail']);
Route::get('/apidoc/spec', [OpenApiController::class, 'spec']);

// ---- 通知公告（REST：集合 /notice、条目 /notice/{id}）----
// 管理侧
Route::get('/notice', [NoticeController::class, 'index']);
Route::post('/notice', [NoticeController::class, 'save']);
// 定向投放候选（部门 / 角色 / 用户搜索）与已读回执报表
Route::get('/notice/options', [NoticeController::class, 'options']);
Route::get('/notice/users', [NoticeController::class, 'users']);
Route::get('/notice/report', [NoticeController::class, 'report']);
// 阅读侧（登录即可，只看自己的）
Route::get('/notice/my', [NoticeController::class, 'my']);
Route::get('/notice/unread', [NoticeController::class, 'unread']);
Route::post('/notice/mark-read', [NoticeController::class, 'markRead']);
Route::post('/notice/mark-all-read', [NoticeController::class, 'markAllRead']);

// 资源条目：必须最后注册（my / unread / options 等静态段都在前面）
Route::get('/notice/{id}', [NoticeController::class, 'read']);
Route::put('/notice/{id}', [NoticeController::class, 'update']);
Route::patch('/notice/{id}', [NoticeController::class, 'update']);
Route::delete('/notice/{id}', [NoticeController::class, 'delete']);

// ---- 附件 ----
Route::get('/file', [FileController::class, 'index']);
// 整体上传 = 往附件集合里新建一条；分片上传的三个端点仍是 `/file/upload/*`（上传会话协议）
Route::post('/file', [FileController::class, 'upload']);
// 分片上传（P2-9）：init（可秒传）→ chunk（可续传）→ complete（合并入库）
Route::post('/file/upload/init', [FileController::class, 'uploadInit']);
Route::post('/file/upload/chunk', [FileController::class, 'uploadChunk']);
Route::post('/file/upload/complete', [FileController::class, 'uploadComplete']);
// 批量移动是动作（ids 数组 + 目标分类）
Route::post('/file/actions/move', [FileController::class, 'move']);
// 附件公开状态（单个）：私有附件直链失效，只能登录后经 /file/download 读取
Route::post('/file/public', [FileController::class, 'setPublic']);
Route::get('/file/download', [FileController::class, 'download']);
// 附件挂载（业务对象 = owner_type + owner_id，field 区分同一对象的多组附件）
Route::get('/file/attached', [FileController::class, 'attached']);
Route::post('/file/actions/attach', [FileController::class, 'attach']);
Route::post('/file/actions/detach', [FileController::class, 'detach']);
// 附件分类（REST：集合 /file/category、条目 /file/category/{id}）
Route::get('/file/category', [FileController::class, 'category']);
Route::post('/file/category', [FileController::class, 'categorySave']);
// 资源条目：必须最后注册
Route::put('/file/category/{id}', [FileController::class, 'categoryUpdate']);
Route::delete('/file/category/{id}', [FileController::class, 'categoryDelete']);
Route::delete('/file/{id}', [FileController::class, 'delete']);

// ---- 定时任务 ----
Route::get('/crontab', [CrontabController::class, 'index']);
Route::get('/crontab/targets', [CrontabController::class, 'targets']);
Route::get('/crontab/logs', [CrontabController::class, 'logs']);
Route::post('/crontab', [CrontabController::class, 'save']);
// 立即执行一次（不看 cron 表达式，跑完写 job 日志）——动作型
Route::post('/crontab/actions/run', [CrontabController::class, 'run']);

// 资源条目：必须最后注册
Route::put('/crontab/{id}', [CrontabController::class, 'update']);
Route::patch('/crontab/{id}', [CrontabController::class, 'update']);
Route::delete('/crontab/{id}', [CrontabController::class, 'delete']);

// ---- 数据库备份 / 还原（F3；还原是破坏性动作，仅授平台超管）----
Route::get('/backup', [BackupController::class, 'index']);
// 手动备份 = 往备份集合里新建一条
Route::post('/backup', [BackupController::class, 'create']);
// 批量删除 / 还原都是动作（ids / id + tables + confirm 在请求体里）
Route::post('/backup/actions/batch-delete', [BackupController::class, 'delete']);
Route::post('/backup/actions/restore', [BackupController::class, 'restore']);
Route::get('/backup/download', [BackupController::class, 'download']);
Route::get('/backup/tables', [BackupController::class, 'tables']);

// ---- 在线命令终端（F2：命令表在 config/terminal.php，执行走 terminal 队列）----
Route::get('/terminal', [TerminalController::class, 'index']);
Route::get('/terminal/history', [TerminalController::class, 'history']);
Route::get('/terminal/logs', [TerminalController::class, 'logs']);
Route::post('/terminal/actions/run', [TerminalController::class, 'run']);

// ---- 作业队列（F5，任务中心 tab：权限节点挂在「定时任务」菜单下）----
Route::get('/job', [JobController::class, 'index']);
Route::get('/job/stats', [JobController::class, 'stats']);
Route::get('/job/logs', [JobController::class, 'logs']);
Route::post('/job/retry', [JobController::class, 'retry']);
// 批量重放（死信队列出口）：与单条重试分开授权
Route::post('/job/actions/batch-retry', [JobController::class, 'batchRetry']);
// 批量移除是动作（ids 在请求体里）
Route::post('/job/actions/batch-delete', [JobController::class, 'remove']);

// ---- 代码生成器 ----
// 可用性探针：页面据此渲染「未启用」提示，避免点进去才吃 403 弹窗
Route::get('/generator/status', [GeneratorController::class, 'status']);
Route::get('/generator/tables', [GeneratorController::class, 'tables']);
Route::get('/generator/columns', [GeneratorController::class, 'columns']);
Route::post('/generator/actions/preview', [GeneratorController::class, 'preview']);
Route::post('/generator/actions/generate', [GeneratorController::class, 'generate']);

// ---- 自动升级（从上游镜像同步框架代码） ----
Route::get('/upgrade', [UpgradeController::class, 'index']);
Route::get('/upgrade/check', [UpgradeController::class, 'check']);
Route::get('/upgrade/tags', [UpgradeController::class, 'tags']);
// 升级是两步动作（先拉代码建会话、再执行），成对收口到 actions
Route::post('/upgrade/actions/init', [UpgradeController::class, 'init']);
Route::post('/upgrade/actions/run', [UpgradeController::class, 'run']);

// ---- 前端异常上报（匿名可写，见 ClientErrorController 的说明）----
Route::post('/client-error', [ClientErrorController::class, 'report']);

// ---- 代码生成器产出的模块路由（config/route/*.php） ----
foreach (glob(__DIR__ . '/route/*.php') ?: [] as $__routeFile) {
    require $__routeFile;
}
