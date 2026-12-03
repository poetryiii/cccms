-- =====================================================================
-- CCCMS 核心表结构（MySQL 8.0.16+ / InnoDB / utf8mb4）
--
-- 约定：
--   * create_time / update_time 由数据库默认值维护，业务代码不需要写；
--   * 业务主数据用 delete_time 软删除（NULL = 未删除），关联表 / 日志 / 配置不软删；
--   * 枚举列一律加 CHECK：8.0.16 起真正生效，写错值直接报错（8.0 之前的版本只解析不执行）；
--   * 排序规则统一写 COLLATE=utf8mb4_0900_ai_ci（8.0 默认），
--     四个插件的表因此天然同排序规则，跨插件按字符串 JOIN 不会 #1267；
--   * 存放 JSON 的列一律用原生 json 类型（8.0 才有）：写入必须是合法 JSON，
--     非法值直接 #3140 拒绝；模型侧仍有 `$json` / `$type = ['x' => 'json']`
--     做「数组 ⇄ JSON」转换，业务代码照旧传数组即可；
--     接口原文这种**不保证是合法 JSON** 的留档列仍用 text；
--   * 索引键上限 3072 字节（8.0 默认 DYNAMIC 行格式，utf8mb4 下 varchar(768) 封顶），
--     所以本文件不再写前缀长度，联合唯一键直接用整列；
--   * 建表只用 CREATE TABLE IF NOT EXISTS，可重复执行（`php webman cccms:db-upgrade`）。
--     所有表、列、索引、约束的最终形态都在本文件里，不再靠增量 SQL 文件拼出来：
--     结构变更直接改本文件，重建 = DROP TABLE 后重跑本文件。
--   * 版本化迁移能力保留（Migrator / cccms:db-migrate / sys_migration），
--     `db/migrations/` 只放「本次发布之后新增」的变更，命名 YYYYMMDDHHMMSS_描述.sql。
--     把某条迁移的效果也写进本文件时，必须同步抬升下面的 @schema-baseline，
--     否则全新库会重放 ADD COLUMN 并因列已存在而报错。
--   * 已存在的表不会被 CREATE TABLE IF NOT EXISTS 补列，所以运行中的实例只由
--     `db/migrations/*.sql` 做增量演进（MySQL 的 ALTER 没有 IF NOT EXISTS，迁移用
--     版本化 + 断点重放的语义兜底，重复跑已被标记 applied 的迁移不会重放）。
-- @schema-baseline 20261120180000
--     含义：截至该时间戳（含）的结构与初始数据都已写进基座插件的 schema.sql /
--     seed.sql（如 sys_user.must_change_password、sys_config.plugin /
--     admin_only / prev_value / version、sys_role_resource、
--     sys_role.is_readonly / data_scope_map、sys_user.totp_*、sys_file 的媒体列与索引、
--     sys_role_grant_log / sys_change_log / sys_role_scope、sys_dept.path、
--     等）。
--
--     基线覆盖范围内的迁移（含仍留在各插件 db/migrations 里的文件）在全新库只登记
--     为已执行、不重放：它们的效果就是本文件与各插件建表 / 种子脚本的当前形态，
--     重复执行只会报 1060 / 1061（MySQL 的 ALTER 没有 IF NOT EXISTS）。
--     已部署的库不参与该登记，仍按原逻辑重放 pending 迁移。
--
--     后续发版规则：新增一条迁移 = 额外的 `db/migrations/YYYYMMDDHHMMSS_描述.sql`
--     （同时把最终形态写进 schema.sql / seed.sql，并把本行版本号抬到该迁移的版本）。
--     只新增迁移、不改建表脚本时，不要动这一行，让全新库正常重放它。
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------
-- 机器身份（API Key）
--
-- 明文只在创建时返回一次，库里只存 `hash(secret)`：拿到库也换不回凭证。
-- `key_id` 单独一列并加唯一索引，是为了让校验能走索引而不是全表比对；
-- 比对必须 `hash_equals`（定长常量时间），否则可被时间侧信道逐字节猜。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_api_key` (
  `id`           bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id`      bigint unsigned NOT NULL COMMENT '归属账号（权限上限由它决定）',
  `name`         varchar(64)  NOT NULL COMMENT '用途说明',
  `key_id`       char(16)     NOT NULL COMMENT '公开标识（ck_<key_id>_<secret>）',
  `secret_hash`  char(64)     NOT NULL COMMENT 'secret 的 sha256（明文不落库）',
  `scopes`       text         COMMENT '权限白名单 JSON；空数组=继承账号全部权限',
  `status`       tinyint      NOT NULL DEFAULT 1 COMMENT '0停用 1启用',
  `expire_at`    datetime     DEFAULT NULL COMMENT '过期时间(NULL=不过期)',
  `last_used_at` datetime     DEFAULT NULL,
  `last_used_ip` varchar(45)  NOT NULL DEFAULT '',
  `create_time`  datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time`  datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time`  datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_key_id` (`key_id`),
  CONSTRAINT `ck_apikey_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='API Key';

-- ---------------------------------------------------------------------
-- 租户配额：0 = 不限。平台租户（0）永远不受限。
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
-- 用户
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_user` (
  `id`           bigint unsigned NOT NULL AUTO_INCREMENT,
  `username`     varchar(64)  NOT NULL COMMENT '登录账号',
  `password`     varchar(255) NOT NULL DEFAULT '' COMMENT '密码(bcrypt)',
  `totp_secret`  varchar(255) NOT NULL DEFAULT '' COMMENT 'TOTP 密钥(AES-256-GCM 密文，空=未启用)',
  `totp_enabled` tinyint      NOT NULL DEFAULT 0 COMMENT '是否开启双因子 0否 1是',
  `nickname`     varchar(64)  NOT NULL DEFAULT '' COMMENT '昵称',
  `avatar`       varchar(255) NOT NULL DEFAULT '' COMMENT '头像',
  `email`        varchar(128) NOT NULL DEFAULT '' COMMENT '邮箱',
  `phone`        varchar(32)  NOT NULL DEFAULT '' COMMENT '手机号',
  `status`       tinyint      NOT NULL DEFAULT 1 COMMENT '状态 1启用 0禁用',
  `remark`       varchar(255) NOT NULL DEFAULT '' COMMENT '备注',
  `login_time`   datetime     DEFAULT NULL COMMENT '最后登录时间',
  `login_ip`     varchar(64)  NOT NULL DEFAULT '' COMMENT '最后登录IP',
  -- 默认账号 / 管理员重置密码后必须首登改密：标记在库上（不是只在 README 里写一句），
  -- 由 CheckLogin 在鉴权通过后拦截除改密外的全部接口。
  `must_change_password` tinyint NOT NULL DEFAULT 0 COMMENT '1=下次登录必须先修改密码',
  `password_changed_at`  datetime DEFAULT NULL COMMENT '最近一次改密时间',
  `create_time`  datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time`  datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time`  datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  -- 用户名全局唯一：登录入口没有「选空间」这一步，`AuthLogic::attempt()` 按 username 查一行。
  -- 同名会返回不确定的行，等于把口令撞库变成越权登录。
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_status` (`status`),
  KEY `idx_login_time` (`login_time`),
  CONSTRAINT `ck_user_status` CHECK (`status` IN (0, 1)),
  CONSTRAINT `ck_user_totp` CHECK (`totp_enabled` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户表';

-- ---------------------------------------------------------------------
-- 角色（含继承与数据范围）
-- data_scope 默认 4（仅本人）：档位不继承父角色、取最宽松值，
-- 漏配时必须落到最窄档位，否则新建角色会静默拿到全库可见范围。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_role` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `name`        varchar(64)  NOT NULL COMMENT '角色名',
  `code`        varchar(64)  NOT NULL COMMENT '角色标识(唯一)',
  `data_scope`  tinyint      NOT NULL DEFAULT 4 COMMENT '数据范围 1全部 2本部门及以下 3本部门 4仅本人 5自定义',
  `data_scope_map` text      NULL COMMENT '按模块档位覆盖(JSON)：{"order_*":1,"file":4}；键为表名或前缀*，未命中的表沿用 data_scope',
  `is_readonly` tinyint      NOT NULL DEFAULT 0 COMMENT '只读角色 1=是：所有需要权限节点的写请求一律拒绝，与勾选了哪些节点无关',
  `parent_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '父角色(继承)，0=顶级',
  `sort`        int          NOT NULL DEFAULT 0,
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '状态 1启用 0禁用',
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_parent` (`parent_id`),
  CONSTRAINT `ck_role_status` CHECK (`status` IN (0, 1)),
  CONSTRAINT `ck_role_scope` CHECK (`data_scope` BETWEEN 1 AND 5),
  CONSTRAINT `ck_role_readonly` CHECK (`is_readonly` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色表';

-- ---------------------------------------------------------------------
-- 用户-角色
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_user_role` (
  `id`      bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_role` (`user_id`, `role_id`),
  -- 反查方向（按角色找用户 / 超管保护名单）走不了 `(user_id, role_id)` 的前导列
  KEY `idx_role` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户角色关联';

-- ---------------------------------------------------------------------
-- 菜单 + 权限节点树（node = slug，全局唯一）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_menu` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `parent_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '父节点',
  `type`        tinyint      NOT NULL DEFAULT 1 COMMENT '1目录 2菜单 3按钮',
  `title`       varchar(64)  NOT NULL COMMENT '名称',
  `path`        varchar(128) NOT NULL DEFAULT '' COMMENT '路由地址(目录/菜单)',
  `component`   varchar(128) NOT NULL DEFAULT '' COMMENT '前端组件路径(菜单)',
  `icon`        varchar(64)  NOT NULL DEFAULT '' COMMENT '图标',
  `sort`        int          NOT NULL DEFAULT 0,
  `node`        varchar(128) NOT NULL DEFAULT '' COMMENT '权限节点标识 slug(按钮必填)',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1显示 0隐藏',
  `keep_alive`  tinyint      NOT NULL DEFAULT 0 COMMENT '是否缓存 1是 0否',
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_node` (`node`),
  KEY `idx_parent` (`parent_id`),
  CONSTRAINT `ck_menu_type` CHECK (`type` IN (1, 2, 3)),
  CONSTRAINT `ck_menu_status` CHECK (`status` IN (0, 1)),
  CONSTRAINT `ck_menu_keep_alive` CHECK (`keep_alive` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='菜单权限节点表';

-- ---------------------------------------------------------------------
-- 角色-节点授权
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_role_node` (
  `id`      bigint unsigned NOT NULL AUTO_INCREMENT,
  `role_id` bigint unsigned NOT NULL,
  `node`    varchar(128) NOT NULL COMMENT 'slug',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_node` (`role_id`, `node`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色节点授权';

-- ---------------------------------------------------------------------
-- 角色-业务资源授权
--
-- 功能权限（sys_role_node）只回答「能不能点」，数据档位（sys_role.data_scope）只回答
-- 「按人/部门看到多宽」，都回答不了「这个角色只能看这 5 个广告账户 / 这 3 个企业」。
-- 本表补的就是这一维：角色 → 具体业务资源白名单。
--
-- resource_id 用 varchar 而不是 bigint：外部平台企业 ID、外部平台账户 ID 本来就是字符串，
-- 用数值列会把「00123」和「123」压成同一个。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_role_resource` (
  `id`            bigint unsigned NOT NULL AUTO_INCREMENT,
  `role_id`       bigint unsigned NOT NULL COMMENT '角色ID',
  `resource_type` varchar(32)  NOT NULL COMMENT '资源类型（由业务插件在 db/role_resource.php 登记，见 RoleResourceRegistry）',
  `resource_id`   varchar(64)  NOT NULL COMMENT '业务资源ID（字符串原样保存）',
  `create_time`   datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_res` (`role_id`, `resource_type`, `resource_id`),
  KEY `idx_res` (`resource_type`, `resource_id`),
  KEY `idx_role` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色业务资源授权';

-- ---------------------------------------------------------------------
-- 角色授权变更流水
--
-- 和 sys_log 的分工：sys_log 记的是「谁调了保存角色的接口、传了什么参数」——
-- 一次保存改 20 个节点只留一条记录，事后无法回答「『用户删除』这个权限，
-- 历史上被谁动过、什么时候没的」。本表按**每个节点一行**记差异，
-- 这是授权变更唯一可追溯的粒度。
--
-- 只记授权相关变化（节点授予/收回、数据档位、角色新建/删除）；
-- 角色名、备注这类普通字段的修改仍归 sys_log，两者不重复。
--
-- role_name / target_title 是**快照**：角色改名、菜单节点被删之后，
-- 历史流水仍然要能读懂，所以不回查、不做外键。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_role_grant_log` (
  `id`            bigint unsigned NOT NULL AUTO_INCREMENT,
  `role_id`       bigint unsigned NOT NULL COMMENT '角色ID',
  `role_name`     varchar(64)  NOT NULL DEFAULT '' COMMENT '角色名(变更时快照)',
  `action`        varchar(16)  NOT NULL COMMENT 'create新建 delete删除 grant授予 revoke收回 change改档位',
  `target`        varchar(128) NOT NULL DEFAULT '' COMMENT '变更对象：节点slug / data_scope / 空=角色级事件',
  `target_title`  varchar(128) NOT NULL DEFAULT '' COMMENT '对象标题(节点标题快照)',
  `before_value`  varchar(64)  NOT NULL DEFAULT '' COMMENT '变更前(节点为空; 档位为旧值)',
  `after_value`   varchar(64)  NOT NULL DEFAULT '' COMMENT '变更后(节点为1; 档位为新值)',
  `operator_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '操作人ID',
  `operator_name` varchar(64)  NOT NULL DEFAULT '' COMMENT '操作人(快照)',
  `trace_id`      varchar(32)  NOT NULL DEFAULT '' COMMENT '关联请求链路ID(可与 sys_log 互查)',
  `create_time`   datetime     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_role_time` (`role_id`, `create_time`),
  KEY `idx_target` (`target`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色授权变更流水';

-- ---------------------------------------------------------------------
-- 部门（无限级）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_dept` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `parent_id`   bigint unsigned NOT NULL DEFAULT 0,
  -- 层级路径（materialized path）：`1/3/12`，由 DeptLogic 维护。
  -- 「本部门及以下」= `path = 1/3 OR path LIKE '1/3/%'`，一次索引前缀扫描；
  -- 此前只能把整棵树读进内存再 BFS，部门上千时每次数据范围判定都要付一次全表遍历。
  `path`        varchar(255) NOT NULL DEFAULT '' COMMENT '层级路径(id链, 如 1/3/12)',
  `name`        varchar(64)  NOT NULL COMMENT '部门名',
  `leader`      varchar(64)  NOT NULL DEFAULT '' COMMENT '负责人',
  `phone`       varchar(32)  NOT NULL DEFAULT '',
  `email`       varchar(128) NOT NULL DEFAULT '',
  `sort`        int          NOT NULL DEFAULT 0,
  `status`      tinyint      NOT NULL DEFAULT 1,
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_path` (`path`),
  CONSTRAINT `ck_dept_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='部门表';

-- ---------------------------------------------------------------------
-- 用户-部门（多对多）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_user_dept` (
  `id`      bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `dept_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_dept` (`user_id`, `dept_id`),
  -- 「本部门 / 及以下」的数据范围按 dept_id 反查成员
  KEY `idx_dept` (`dept_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户部门关联';

-- ---------------------------------------------------------------------
-- 部门-角色
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_dept_role` (
  `id`      bigint unsigned NOT NULL AUTO_INCREMENT,
  `dept_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dept_role` (`dept_id`, `role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='部门角色关联';

-- ---------------------------------------------------------------------
-- 岗位
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_post` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `code`        varchar(64)  NOT NULL COMMENT '岗位编码',
  `name`        varchar(64)  NOT NULL COMMENT '岗位名',
  `sort`        int          NOT NULL DEFAULT 0,
  `status`      tinyint      NOT NULL DEFAULT 1,
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  CONSTRAINT `ck_post_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='岗位表';

-- ---------------------------------------------------------------------
-- 用户-岗位
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_user_post` (
  `id`      bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `post_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_post` (`user_id`, `post_id`),
  -- 按岗位绑定规则 / 统计岗位人数时反查
  KEY `idx_post` (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='用户岗位关联';

-- ---------------------------------------------------------------------
-- 数据权限规则（行级 + 字段级）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_data_rule` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `name`        varchar(64)  NOT NULL DEFAULT '' COMMENT '规则名',
  `user_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '绑定用户 0=不限',
  `post_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '绑定岗位 0=不限',
  `dept_ids`    json         DEFAULT NULL COMMENT '绑定部门 ID 数组（原生 json）；NULL=不限',
  `role_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '绑定角色 0=不限',
  `bind_mode`   varchar(8)   NOT NULL DEFAULT 'or' COMMENT '绑定组合方式 or=任一命中 and=已填写的全部命中',
  `table_name`  varchar(64)  NOT NULL DEFAULT '' COMMENT '目标表(不含前缀)，空=不限表',
  `field`       varchar(64)  NOT NULL DEFAULT '' COMMENT '字段名',
  `action`      varchar(16)  NOT NULL DEFAULT 'row' COMMENT 'row/hidden/readonly/mask/encrypt',
  `operator`    varchar(16)  NOT NULL DEFAULT '=' COMMENT '行级操作符',
  `value`       varchar(255) NOT NULL DEFAULT '' COMMENT '行级取值(逗号分隔；动态变量如 {dept.subtree})',
  `value_type`  varchar(16)  NOT NULL DEFAULT 'static' COMMENT '取值类型 static 静态 dynamic 动态变量',
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_post` (`post_id`),
  KEY `idx_role` (`role_id`),
  -- 规则编译 / 列表筛选 / 写入查重都按这两列过滤（存量为 idx_table_field 迁移补的同一索引）
  KEY `idx_table_field` (`table_name`, `field`),
  CONSTRAINT `ck_rule_bind_mode` CHECK (`bind_mode` IN ('or', 'and')),
  CONSTRAINT `ck_rule_action` CHECK (`action` IN ('row', 'hidden', 'readonly', 'mask', 'encrypt')),
  CONSTRAINT `ck_rule_operator` CHECK (`operator` IN ('=', '!=', '<>', '>', '>=', '<', '<=', 'like', 'in', 'between')),
  CONSTRAINT `ck_rule_value_type` CHECK (`value_type` IN ('static', 'dynamic'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='数据权限规则';

-- ---------------------------------------------------------------------
-- 数据权限受控表（哪些表可以配「自定义规则」）
-- 未登记不代表没有数据权限：预设基线由模型声明决定，与登记无关。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_data_scope_table` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `table_name`  varchar(64)  NOT NULL COMMENT '表名(不含前缀)',
  `label`       varchar(64)  NOT NULL DEFAULT '' COMMENT '语义名，留空则取表注释',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1受控 0停用',
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  -- 每个租户都要能登记自己的 dept / user 等受控表；
  -- 全局唯一时只有第一个登记的租户能配规则，其余租户的「自定义」档位直接空白页。
  UNIQUE KEY `uk_table` (`table_name`),
  CONSTRAINT `ck_scope_table_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='数据权限受控表';

-- ---------------------------------------------------------------------
-- 通用分类（多模块共用，按 module 区分；可层级）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_category` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `module`      varchar(32)  NOT NULL DEFAULT '' COMMENT '所属模块 dict/file',
  `parent_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '上级分类，0=顶级',
  `name`        varchar(64)  NOT NULL COMMENT '分类名',
  `sort`        int          NOT NULL DEFAULT 0,
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1启用 0禁用',
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_module` (`module`, `parent_id`),
  CONSTRAINT `ck_category_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='通用分类';

-- ---------------------------------------------------------------------
-- 数据字典
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_dict_type` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `category_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '分类ID(0=未分类)',
  `name`        varchar(64) NOT NULL COMMENT '字典名',
  `type`        varchar(64) NOT NULL COMMENT '字典类型标识',
  `status`      tinyint     NOT NULL DEFAULT 1,
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime    DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime    DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_type` (`type`),
  KEY `idx_category` (`category_id`),
  CONSTRAINT `ck_dict_type_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='字典类型';

CREATE TABLE IF NOT EXISTS `sys_dict_data` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `type_id`     bigint unsigned NOT NULL COMMENT '字典类型ID',
  `label`       varchar(64)  NOT NULL COMMENT '显示名',
  `value`       varchar(128) NOT NULL COMMENT '值',
  `sort`        int          NOT NULL DEFAULT 0,
  `status`      tinyint      NOT NULL DEFAULT 1,
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_type` (`type_id`),
  CONSTRAINT `ck_dict_data_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='字典数据';

-- ---------------------------------------------------------------------
-- 系统配置
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_config` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `name`        varchar(64)  NOT NULL COMMENT '配置键（插件项为 plugin.{插件}.{键}）',
  -- 插件维度：空串 = 系统级（存量行全部如此）；配置页按它分 Tab。
  -- 键名仍带 plugin. 前缀（命名空间），这一列只是「归属」的显式冗余，便于按插件取数与停用。
  `plugin`      varchar(32)  NOT NULL DEFAULT '' COMMENT '所属插件(空=系统级)',
  `title`       varchar(64)  NOT NULL DEFAULT '' COMMENT '配置名',
  `type`        varchar(32)  NOT NULL DEFAULT 'input' COMMENT 'input/switch/select/input-number/textarea/radio/password/color',
  `value`       text         COMMENT '配置值（当前生效值）',
  -- 上一版值只留一版：需求是「回滚上一版」，留全量版本史会让配置表膨胀，
  -- 逐版历史在 sys_change_log 里（每次保存都记改前/改后）。
  `prev_value`  text         COMMENT '上一版值（回滚用）',
  `version`     int unsigned NOT NULL DEFAULT 1 COMMENT '版本号（每次保存/回滚 +1）',
  `options`     json         DEFAULT NULL COMMENT 'select/radio 的候选值数组（原生 json）',
  `group`       varchar(32)  NOT NULL DEFAULT '' COMMENT '分组',
  `sort`        int          NOT NULL DEFAULT 0,
  `admin_only`  tinyint      NOT NULL DEFAULT 0 COMMENT '仅超管可改(1=是)',
  `status`      tinyint      NOT NULL DEFAULT 1,
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_plugin_group` (`plugin`, `group`, `sort`),
  CONSTRAINT `ck_config_status` CHECK (`status` IN (0, 1)),
  CONSTRAINT `ck_config_type` CHECK (`type` IN ('input', 'switch', 'select', 'input-number', 'textarea', 'radio', 'password', 'color'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='系统配置';

-- ---------------------------------------------------------------------
-- 操作日志（登录记录 path=/auth/login）
-- 链式哈希：空串 = 未纳入链（降级写入的行）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_log` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id`     bigint unsigned NOT NULL DEFAULT 0,
  `username`    varchar(64)  NOT NULL DEFAULT '',
  `method`      varchar(16)  NOT NULL DEFAULT '',
  `path`        varchar(255) NOT NULL DEFAULT '',
  `node`        varchar(128) NOT NULL DEFAULT '' COMMENT '权限节点 slug',
  `title`       varchar(128) NOT NULL DEFAULT '' COMMENT '语义化操作名(取自权限注解)',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1成功 0失败',
  `message`     varchar(255) NOT NULL DEFAULT '' COMMENT '结果说明(登录失败原因等)',
  `trace_id`    varchar(32)  NOT NULL DEFAULT '' COMMENT '请求链路 ID',
  `action_id`   varchar(32)  NOT NULL DEFAULT '' COMMENT '操作 ID(一次用户操作的多个请求共用)',
  `session_id`  varchar(32)  NOT NULL DEFAULT '' COMMENT '会话 ID',
  `ip`          varchar(64)  NOT NULL DEFAULT '',
  `ua`          varchar(255) NOT NULL DEFAULT '',
  -- 设备画像维度（借鉴 who.1ms.dog 的「服务器看到的」）：仅落库、不进审计哈希
  -- （见 LogChain::STORE_FIELDS），因此既新增可筛选的设备维度，又不破坏既有审计链。
  `device_fp`   char(64)    NOT NULL DEFAULT '' COMMENT '设备指纹(SHA-256，由 WebGL/Canvas/字体/屏幕/CPU 派生，跨请求一致)',
  `country_ip`  varchar(32)  NOT NULL DEFAULT '' COMMENT 'IP 地理国家(服务端 GeoIp，如 中国/日本)',
  `risk_level`  tinyint      NOT NULL DEFAULT 0 COMMENT '风险等级 0正常 1注意 2高风险(代理/UA与平台矛盾等)',
  `params`      text         COMMENT '请求参数(query + body，已脱敏)',
  `result`      text         COMMENT '执行结果',
  `status_code` int          NOT NULL DEFAULT 200,
  `cost`        int          NOT NULL DEFAULT 0 COMMENT '耗时(ms)',
  `prev_hash`    char(64)     NOT NULL DEFAULT '' COMMENT '上一条记录的 row_hash',
  `row_hash`     char(64)     NOT NULL DEFAULT '' COMMENT '本行哈希 HMAC-SHA256(prev_hash + 规范化行内容)',
  `create_time`  datetime     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  -- 日志列表默认按时间倒序翻页（导出、清空、归档也走它）
  KEY `idx_user` (`user_id`),
  KEY `idx_create_time` (`create_time`),
  KEY `idx_node` (`node`),
  KEY `idx_trace_id` (`trace_id`),
  KEY `idx_action_id` (`action_id`),
  KEY `idx_session_id` (`session_id`),
  KEY `idx_device_fp` (`device_fp`),
  KEY `idx_country_ip` (`country_ip`),
  KEY `idx_risk_level` (`risk_level`),
  CONSTRAINT `ck_log_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='操作日志';

-- ---------------------------------------------------------------------
-- 设备画像（一次会话一行，由 ClientProfile 中间件 INSERT IGNORE 写入）
--
-- 与 sys_log 的关系：sys_log 只存「可筛选的精简维度」(device_fp / country_ip /
-- risk_level)，完整画像(屏幕/显卡/指纹哈希/详细信号)放这里，按 session_id 关联，
-- 避免每条日志都重复整段 JSON。详情抽屉按 session_id 读取渲染「设备画像」。
-- 这条表不进审计链（不是审计事实，且高频可丢），按 session_id 关联查询。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_log_client` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_id`  varchar(32)  NOT NULL COMMENT '会话ID(UK，一次页面会话一行)',
  `user_id`     bigint unsigned NOT NULL DEFAULT 0,
  `device_fp`   char(64)     NOT NULL DEFAULT '' COMMENT '设备指纹(SHA-256)',
  `ip`          varchar(64)  NOT NULL DEFAULT '',
  `ua`          varchar(255) NOT NULL DEFAULT '',
  `tz_client`   varchar(32)  NOT NULL DEFAULT '' COMMENT '客户端时区(Intl)',
  `tz_ip`       varchar(32)  NOT NULL DEFAULT '' COMMENT 'IP 地理时区(服务端)',
  `lang`        varchar(32)  NOT NULL DEFAULT '' COMMENT '首选语言(如 zh-CN)',
  `country`     varchar(32)  NOT NULL DEFAULT '' COMMENT 'IP 地理国家',
  `isp`         varchar(64)  NOT NULL DEFAULT '' COMMENT '运营商/机房(代理识别用)',
  `gpu`         varchar(128) NOT NULL DEFAULT '' COMMENT 'WebGL 显卡(UNMASKED_RENDERER)',
  `screen`      varchar(32)  NOT NULL DEFAULT '' COMMENT '屏幕(如 2560x1440@2)',
  `hardware_concurrency` int  NOT NULL DEFAULT 0 COMMENT 'CPU 线程数',
  `webgl_hash`  varchar(64)  NOT NULL DEFAULT '' COMMENT 'WebGL 渲染哈希',
  `canvas_hash` varchar(64)  NOT NULL DEFAULT '' COMMENT 'Canvas 哈希',
  `fonts_hash`  varchar(64)  NOT NULL DEFAULT '' COMMENT '字体哈希',
  `client`      json         COMMENT '完整画像明细(屏幕/色深/触控/深浅色/自动化等)',
  `proxy_flag`  tinyint      NOT NULL DEFAULT 0 COMMENT '1=机房/代理出口',
  `risk_level`  tinyint      NOT NULL DEFAULT 0 COMMENT '0正常 1注意 2高风险',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_session` (`session_id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_device_fp` (`device_fp`),
  KEY `idx_country` (`country`),
  KEY `idx_risk` (`risk_level`),
  CONSTRAINT `ck_log_client_proxy` CHECK (`proxy_flag` IN (0, 1)),
  CONSTRAINT `ck_log_client_risk`  CHECK (`risk_level` IN (0, 1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='设备画像(会话级)';

-- ---------------------------------------------------------------------
-- 审计链状态（单行表）：只查最大 id 无法发现「尾行被删」，
-- 因此链尾单独落一行；anchor 是校验起点（归档 / 清理会合法移除头部）。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_log_chain` (
  `id`          tinyint unsigned NOT NULL COMMENT '固定为 1（单行表）',
  `tail_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '链尾记录 id',
  `tail_hash`   char(64)  NOT NULL DEFAULT '' COMMENT '链尾行哈希',
  `anchor_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '校验起点 id（更早的行已归档或清理）',
  `anchor_hash` char(64)  NOT NULL DEFAULT '' COMMENT '校验起点行哈希',
  `update_time` datetime  DEFAULT NULL COMMENT '最后一次推进链的时间',
  PRIMARY KEY (`id`),
  CONSTRAINT `ck_log_chain_single` CHECK (`id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='审计链状态';

-- ---------------------------------------------------------------------
-- 高危操作审批单
--
-- 为什么落库而不是"二次确认字符串"：二次确认只能证明"同一个人点了两次"，
-- 证明不了"第二个人同意"。审批单把申请人、审批人、动作参数、执行结果都固化成
-- 一行可审计的记录；参数以 JSON 存，审批通过后由注册的 handler 按原样执行。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_approval` (
  `id`             bigint unsigned NOT NULL AUTO_INCREMENT,
  `module`         varchar(64)  NOT NULL DEFAULT '' COMMENT '模块：terminal / user / ...',
  `action`         varchar(64)  NOT NULL DEFAULT '' COMMENT '动作码：module.action',
  `title`          varchar(191) NOT NULL DEFAULT '' COMMENT '可读标题（列表页直接显示）',
  `target`         varchar(191) NOT NULL DEFAULT '' COMMENT '作用对象（命令 key / 用户 id 等）',
  `params`         text         COMMENT '动作参数 JSON（脱敏后）',
  `risk`           tinyint      NOT NULL DEFAULT 2 COMMENT '风险等级 2高危 3极高危',
  `reason`         varchar(255) NOT NULL DEFAULT '' COMMENT '申请理由',
  `status`         tinyint      NOT NULL DEFAULT 0 COMMENT '0待审批 1已通过 2已驳回 3已撤回 4执行成功 5执行失败',
  `apply_user_id`  bigint unsigned NOT NULL DEFAULT 0,
  `apply_username` varchar(64)  NOT NULL DEFAULT '',
  `approve_user_id` bigint unsigned NOT NULL DEFAULT 0,
  `approve_username` varchar(64) NOT NULL DEFAULT '',
  `approve_comment` varchar(255) NOT NULL DEFAULT '' COMMENT '审批意见',
  `approve_time`   datetime     DEFAULT NULL,
  `exec_message`   varchar(500) NOT NULL DEFAULT '' COMMENT '执行结果说明',
  `trace_id`       varchar(32)  NOT NULL DEFAULT '' COMMENT '提交时的链路 ID',
  `create_time`    datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time`    datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_apply_user` (`apply_user_id`),
  KEY `idx_approve_user` (`approve_user_id`),
  CONSTRAINT `ck_approval_status` CHECK (`status` IN (0, 1, 2, 3, 4, 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='高危操作审批单';

-- ---------------------------------------------------------------------
-- 附件
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_file` (
  `id`            bigint unsigned NOT NULL AUTO_INCREMENT,
  `name`          varchar(255) NOT NULL DEFAULT '' COMMENT '存储文件名',
  `original_name` varchar(255) NOT NULL DEFAULT '' COMMENT '原始文件名',
  `path`          varchar(255) NOT NULL DEFAULT '' COMMENT '存储路径',
  `url`           varchar(255) NOT NULL DEFAULT '' COMMENT '访问URL',
  `category_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '分类ID(0=未分类)',
  `ext`           varchar(16)  NOT NULL DEFAULT '',
  `mime`          varchar(64)  NOT NULL DEFAULT '',
  `size`          bigint       NOT NULL DEFAULT 0 COMMENT '字节',
  -- 媒体元数据（视频）：上传时由基座 MediaProcessor 探一次，所有调用方共用
  `duration`      int unsigned NOT NULL DEFAULT 0 COMMENT '音视频时长(秒)',
  `width`         int unsigned NOT NULL DEFAULT 0 COMMENT '视频/图片宽',
  `height`        int unsigned NOT NULL DEFAULT 0 COMMENT '视频/图片高',
  `cover_path`    varchar(255) NOT NULL DEFAULT '' COMMENT '封面对象路径(视频截帧)',
  `thumb_path`    varchar(255) NOT NULL DEFAULT '' COMMENT '缩略图对象路径(图片)',
  `driver`        varchar(16)  NOT NULL DEFAULT 'local',
  `hash`          varchar(64)  NOT NULL DEFAULT '' COMMENT 'sha1',
  `is_public`     tinyint      NOT NULL DEFAULT 0 COMMENT '1=匿名可读 0=私有(仅登录后经下载接口)',
  `create_by`     bigint unsigned NOT NULL DEFAULT 0,
  `create_time`   datetime     DEFAULT CURRENT_TIMESTAMP,
  `delete_time`   datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_hash` (`hash`),
  KEY `idx_category` (`category_id`),
  KEY `idx_path` (`path`),
  -- 文件名列表搜索走前缀匹配（`name%`）：整列索引（varchar(255) = 1020 字节，
  -- 远低于 3072 上限）；包含匹配（`%name%`）本来也用不上任何索引
  KEY `idx_original_name` (`original_name`),
  -- 扩展名是精确筛选（枚举值），单独建索引让「只看图片」这类过滤不必全表扫
  KEY `idx_ext` (`ext`),
  -- 封面 / 缩略图直链要按派生对象路径反查父附件（判断公开性），见 StorageGuard
  KEY `idx_cover_path` (`cover_path`),
  KEY `idx_thumb_path` (`thumb_path`),
  CONSTRAINT `ck_file_public` CHECK (`is_public` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='附件表';

-- ---------------------------------------------------------------------
-- 附件—业务对象关联（附件统一挂载）
--
-- 业务侧不再自己存 `file_id`：`owner_type`（`插件:模块`）+ `owner_id` 指向业务对象，
-- `field` 区分同一对象的多组附件（avatar / contract / 空=默认组）。
-- 一个附件可以被多个业务对象引用，解挂只删关联行，不删附件本身。
--
-- 不软删、不做行级数据权限：可见性由业务对象与附件自身决定；
-- 附件**彻底删除**时由 FileMount::detachFiles() 清理这里的行。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_file_relation` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `owner_type`  varchar(64)  NOT NULL COMMENT '业务对象类型(插件:模块, 如 cccms:user)',
  `owner_id`    bigint unsigned NOT NULL COMMENT '业务对象ID',
  `field`       varchar(64)  NOT NULL DEFAULT '' COMMENT '附件分组(avatar/contract…, 空=默认)',
  `file_id`     bigint unsigned NOT NULL COMMENT '附件ID',
  `sort`        int          NOT NULL DEFAULT 0 COMMENT '同组内顺序',
  `create_by`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '挂载人ID',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_owner_file` (`owner_type`, `owner_id`, `field`, `file_id`),
  KEY `idx_file` (`file_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='附件-业务对象关联';

-- ---------------------------------------------------------------------
-- 定时任务
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_crontab` (
  `id`             bigint unsigned NOT NULL AUTO_INCREMENT,
  `name`           varchar(64)  NOT NULL COMMENT '任务名称',
  `group_name`     varchar(32)  NOT NULL DEFAULT '' COMMENT '任务分组(仅用于归类与筛选)',
  `expression`     varchar(64)  NOT NULL COMMENT 'cron 表达式（秒 分 时 日 月 周，六段）',
  `target`         varchar(255) NOT NULL COMMENT '执行目标：实现 CrontabTask 的类名',
  `params`         json         DEFAULT NULL COMMENT '参数对象（原生 json；任务侧按数组取）',
  `status`         tinyint      NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `overlap`        varchar(8)   NOT NULL DEFAULT 'skip' COMMENT '重叠策略 skip=跳过 allow=允许并发',
  `long_running`   tinyint      NOT NULL DEFAULT 0 COMMENT '1=长任务，投递作业队列异步执行（不占调度 tick）',
  `timeout`        int          NOT NULL DEFAULT 0 COMMENT '超时秒数，0=不限',
  `retry_times`    tinyint      NOT NULL DEFAULT 0 COMMENT '失败后的重试次数',
  `retry_interval` int          NOT NULL DEFAULT 60 COMMENT '重试间隔(秒)',
  `running`        tinyint      NOT NULL DEFAULT 0 COMMENT '是否运行中 1是 0否',
  `running_at`     datetime     DEFAULT NULL COMMENT '本次开始运行时间',
  `remark`         varchar(255) NOT NULL DEFAULT '',
  `last_run_time`  datetime     DEFAULT NULL,
  `next_run_time`  datetime     DEFAULT NULL,
  `create_time`    datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time`    datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time`    datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  CONSTRAINT `ck_crontab_status` CHECK (`status` IN (0, 1)),
  CONSTRAINT `ck_crontab_running` CHECK (`running` IN (0, 1)),
  CONSTRAINT `ck_crontab_long_running` CHECK (`long_running` IN (0, 1)),
  CONSTRAINT `ck_crontab_overlap` CHECK (`overlap` IN ('skip', 'allow'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='定时任务';

CREATE TABLE IF NOT EXISTS `sys_crontab_log` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `crontab_id`  bigint unsigned NOT NULL DEFAULT 0,
  `name`        varchar(64)  NOT NULL DEFAULT '',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1成功 0失败 2跳过(上次未结束) 3超时释放',
  `source`      varchar(16)  NOT NULL DEFAULT 'cron' COMMENT '触发来源 cron/retry/manual/timeout',
  `output`      text         COMMENT '输出 / 异常信息',
  `cost`        int          NOT NULL DEFAULT 0 COMMENT '耗时(ms)',
  `run_time`    datetime     DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_crontab` (`crontab_id`),
  KEY `idx_run_time` (`run_time`),
  CONSTRAINT `ck_crontab_log_status` CHECK (`status` IN (0, 1, 2, 3)),
  CONSTRAINT `ck_crontab_log_source` CHECK (`source` IN ('cron', 'retry', 'manual', 'timeout'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='定时任务执行日志';

-- ---------------------------------------------------------------------
-- 数据库备份记录（F3）：文件本体在 runtime/backups（不进 public），这里只存元信息
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_db_backup` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `file_name`   varchar(120)  NOT NULL COMMENT '归档文件名（.sql.gz）',
  `file_path`   varchar(255)  NOT NULL COMMENT '相对 runtime 的路径',
  `size`        bigint unsigned NOT NULL DEFAULT 0 COMMENT '归档字节数',
  `checksum`    char(64)      NOT NULL DEFAULT '' COMMENT 'sha256，还原前校验',
  `engine`      varchar(16)   NOT NULL DEFAULT '' COMMENT 'mysqldump / pdo（pdo 无一致性快照）',
  `table_count` int unsigned  NOT NULL DEFAULT 0 COMMENT '归档内的表数',
  `row_count`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '仅 pdo 精确统计；mysqldump 为 0',
  `kind`        varchar(16)   NOT NULL DEFAULT 'manual' COMMENT 'manual / cron / pre_restore',
  `status`      tinyint       NOT NULL DEFAULT 0 COMMENT '0 进行中 / 1 完成 / 2 失败',
  `duration`    int unsigned  NOT NULL DEFAULT 0 COMMENT '耗时(ms)',
  `error`       varchar(500)  NOT NULL DEFAULT '',
  `user_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '发起人；定时任务为 0',
  `create_time` datetime DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_kind_status` (`kind`, `status`),
  KEY `idx_create` (`create_time`),
  CONSTRAINT `ck_db_backup_status` CHECK (`status` IN (0, 1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='数据库备份记录';

-- ---------------------------------------------------------------------
-- 异步作业队列（DB 为事实源，进程只做「取一条 → 执行 → 落结果」）
--
-- 与 sys_crontab 的分工：crontab 回答「什么时候跑」（时间维度），job 回答
-- 「替我做一次」（事件维度）。两者不要互相替代：把一次性任务塞进 crontab 会
-- 变成「每秒扫表 + 状态位」的伪队列。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_job` (
  `id`           bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue`        varchar(32)  NOT NULL DEFAULT 'default' COMMENT '队列名（隔离不同业务）',
  `target`       varchar(191) NOT NULL COMMENT '实现 JobHandler 的类名',
  `payload`      json         DEFAULT NULL COMMENT '参数对象（原生 json，JobQueue 投递时写入）',
  `status`       tinyint      NOT NULL DEFAULT 0 COMMENT '0待执行 1执行中 2成功 3失败待重试 4死信',
  `attempts`     tinyint      NOT NULL DEFAULT 0 COMMENT '已尝试次数（认领时 +1）',
  `max_attempts` tinyint      NOT NULL DEFAULT 3 COMMENT '最大尝试次数',
  `available_at` datetime     NOT NULL COMMENT '最早可执行时间（延迟投递 / 退避重试）',
  `reserved_at`  datetime     DEFAULT NULL COMMENT '认领时间（进程被 kill 后靠它回收）',
  `runner`       varchar(100) NOT NULL DEFAULT '' COMMENT '持有者 主机名#PID（慢作业探活，死进程才回收）',
  `finished_at`  datetime     DEFAULT NULL COMMENT '结束时间（成功或死信）',
  -- 幂等键：非空时同一键只允许一条**未结束**的作业；结束时置回 NULL 释放槽位。
  -- MySQL 的唯一索引允许多个 NULL，正好等价于「部分唯一索引」。
  `unique_key`   varchar(191) DEFAULT NULL COMMENT '幂等键（非空时唯一）',
  `last_error`   varchar(500) NOT NULL DEFAULT '' COMMENT '最近一次失败原因',
  `create_time`  datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time`  datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_job_unique` (`unique_key`),
  KEY `idx_status_available` (`status`, `available_at`),
  KEY `idx_queue_status` (`queue`, `status`),
  CONSTRAINT `ck_job_status` CHECK (`status` IN (0, 1, 2, 3, 4))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='异步作业队列';

CREATE TABLE IF NOT EXISTS `sys_job_log` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `job_id`      bigint unsigned NOT NULL COMMENT '作业ID',
  `attempt`     tinyint        NOT NULL DEFAULT 1 COMMENT '第几次尝试',
  `status`      tinyint        NOT NULL DEFAULT 1 COMMENT '1成功 0失败',
  `cost`        int            NOT NULL DEFAULT 0 COMMENT '耗时(ms)',
  `output`      text           COMMENT '输出摘要 / 失败原因',
  `create_time` datetime       DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_job` (`job_id`),
  KEY `idx_create_time` (`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='作业执行日志';

-- ---------------------------------------------------------------------
-- 异步导出任务（不参与数据权限，按 user_id 归属）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_export_task` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `type`        varchar(32)  NOT NULL DEFAULT '' COMMENT '导出类型 log/user/data_rule',
  `user_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '创建人',
  `params`      json         DEFAULT NULL COMMENT '导出参数对象（原生 json）',
  `status`      tinyint      NOT NULL DEFAULT 0 COMMENT '0待处理 1处理中 2完成 3失败 4已过期',
  `total_rows`  int          NOT NULL DEFAULT 0 COMMENT '导出行数',
  `file_path`   varchar(255) NOT NULL DEFAULT '' COMMENT '归档文件路径（相对 runtime）',
  `file_name`   varchar(128) NOT NULL DEFAULT '' COMMENT '下载文件名',
  `error`       varchar(255) NOT NULL DEFAULT '' COMMENT '失败原因',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_status` (`user_id`, `status`),
  KEY `idx_status` (`status`),
  CONSTRAINT `ck_export_status` CHECK (`status` IN (0, 1, 2, 3, 4))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='异步导出任务';

-- ---------------------------------------------------------------------
-- 通知公告（已读状态记录在 sys_notice_read）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_notice` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `title`       varchar(128) NOT NULL COMMENT '标题',
  `type`        tinyint      NOT NULL DEFAULT 1 COMMENT '1通知 2公告',
  `level`       tinyint      NOT NULL DEFAULT 1 COMMENT '1普通 2重要',
  `content`     text         COMMENT '正文',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1已发布 0草稿',
  `scope`       tinyint      NOT NULL DEFAULT 0 COMMENT '投放范围 0全部用户 1指定部门 2指定角色 3指定用户',
  `publish_at`  datetime     DEFAULT NULL COMMENT '发布时间',
  `expire_at`   datetime     DEFAULT NULL COMMENT '过期时间(NULL=不过期)',
  `read_count`  int          NOT NULL DEFAULT 0 COMMENT '已读人数(冗余计数)',
  `create_by`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '创建人',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_scope` (`scope`),
  KEY `idx_publish_at` (`publish_at`),
  CONSTRAINT `ck_notice_type` CHECK (`type` IN (1, 2)),
  CONSTRAINT `ck_notice_level` CHECK (`level` IN (1, 2)),
  CONSTRAINT `ck_notice_status` CHECK (`status` IN (0, 1)),
  CONSTRAINT `ck_notice_scope` CHECK (`scope` IN (0, 1, 2, 3))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='通知公告';

CREATE TABLE IF NOT EXISTS `sys_notice_target` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `notice_id`   bigint unsigned NOT NULL COMMENT '公告ID',
  `target_type` varchar(16)  NOT NULL DEFAULT 'user' COMMENT '目标类型 dept/role/user',
  `target_id`   bigint unsigned NOT NULL COMMENT '目标ID(部门/角色/用户)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_notice_type_target` (`notice_id`, `target_type`, `target_id`),
  KEY `idx_type_target` (`target_type`, `target_id`),
  CONSTRAINT `ck_notice_target_type` CHECK (`target_type` IN ('dept', 'role', 'user'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='通知公告定向投放';

CREATE TABLE IF NOT EXISTS `sys_notice_read` (
  `id`        bigint unsigned NOT NULL AUTO_INCREMENT,
  `notice_id` bigint unsigned NOT NULL,
  `user_id`   bigint unsigned NOT NULL,
  `read_time` datetime     DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_notice_user` (`notice_id`, `user_id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='通知公告已读';

-- ---------------------------------------------------------------------
-- 业务埋点（前端菜单访问 / 关键按钮点击 / 前端异常）
--
-- 为什么不复用 sys_log：那张表是**审计链**，每写一行都要锁链尾并在事务里推进
-- prev_hash/row_hash。埋点是高频、可丢的事件流（一次菜单切换一条），放进链里会
-- 让所有写请求排在同一把锁上，既拖慢接口，也让「审计链」失去"低频、可逐条核对"的意义。
--
-- 也不参与数据权限（没有模型作用域）：统计接口按时间窗口聚合，
-- 明细只对「查看业务埋点统计」这一权限开放，不下发给业务页面。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_track_event` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id`     bigint unsigned NOT NULL DEFAULT 0 COMMENT '触发用户(0=匿名)',
  `event`       varchar(64)  NOT NULL COMMENT '事件名 menu_view / button_click / client_error',
  `path`        varchar(255) NOT NULL DEFAULT '' COMMENT '前端路由或接口路径',
  `target`      varchar(128) NOT NULL DEFAULT '' COMMENT '事件目标：菜单 path / 按钮标识',
  `value`       int          NOT NULL DEFAULT 0 COMMENT '数值载荷(耗时 ms 等)',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '1正常 0异常',
  `extra`       varchar(512) NOT NULL DEFAULT '' COMMENT '附加信息(已截断)',
  `trace_id`    varchar(32)  NOT NULL DEFAULT '',
  `session_id`  varchar(32)  NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_event_time` (`event`, `create_time`),
  KEY `idx_target_time` (`target`, `create_time`),
  KEY `idx_user_time` (`user_id`, `create_time`),
  CONSTRAINT `ck_track_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='业务埋点事件';

-- ---------------------------------------------------------------------
-- 业务变更事实（改前 / 改后）
--
-- 与 sys_log 的分工是这一条的主轴：
--   * sys_log 答「谁点了什么」—— 一次保存一条，记请求参数与响应；
--   * sys_change_log 答「这条数据被改成了什么」—— **每个字段一行差异**，
--     改前值、改后值、理由都在，才答得出「这个订单改了 7 次，每次改了啥」。
--
-- 写入方：业务在关键写操作里显式调用 `ChangeLog::record()`，**默认不记、
-- 重要资源才开**（全站都记会把这张表写爆，也会把写请求拖慢）。
-- before_value / after_value 只存**发生变化的字段**，不是整行快照：
-- 整行快照在字段多、变更少的场景下体积浪费巨大，查询时还得逐字段比对。
-- 凭据类字段（password / secret / token 等）在写入前即脱敏，不进流水。
-- 不软删（审计事实不随业务数据删除消失），不参与行级数据权限（同 sys_role_grant_log）。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_change_log` (
  `id`            bigint unsigned NOT NULL AUTO_INCREMENT,
  `resource`      varchar(64)  NOT NULL COMMENT '资源类型：业务标识，如 cccms:dict_item',
  `resource_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '资源ID(0=批量或无单条主体)',
  `resource_key`  varchar(128) NOT NULL DEFAULT '' COMMENT '资源名快照(改名/删除后仍可读)',
  `action`        varchar(16)  NOT NULL COMMENT 'create新建 update修改 delete删除',
  `before_value`  json         NULL COMMENT '改前(仅变更字段)',
  `after_value`   json         NULL COMMENT '改后(仅变更字段)',
  `reason`        varchar(255) NOT NULL DEFAULT '' COMMENT '变更理由(业务填)',
  `operator_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '操作人ID',
  `operator_name` varchar(64)  NOT NULL DEFAULT '' COMMENT '操作人快照',
  `trace_id`      varchar(32)  NOT NULL DEFAULT '' COMMENT '链路ID(可与 sys_log 互查)',
  `create_time`   datetime     DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_resource_time` (`resource`, `resource_id`, `create_time`),
  KEY `idx_operator_time` (`operator_id`, `create_time`),
  CONSTRAINT `ck_change_action` CHECK (`action` IN ('create', 'update', 'delete'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='业务变更事实(改前改后)';

-- ---------------------------------------------------------------------
-- 作用域授权（用户 × 角色 × 部门，可带有效期）
--
-- 解决的是「同一个人不能既是 A 部门主管、又是 B 部门组员」：`sys_user_role` 只记
-- 「拥有哪些角色」，角色上的档位（`sys_role.data_scope`）是全局的，一旦给某人
-- 「主管」角色，他在所有部门都是主管。
--
-- 这张表把**授权事实**和**人事事实**分开：
--   * `sys_user_dept` 是人事归属（他在哪个部门上班）；
--   * 本表是「他以某个角色管哪些部门」，读数据范围时与任职部门取并集（`RoleScope::mergeDeptIds()`）。
--
-- 有效期与收回是同一件事的两面：
--   `valid_to` 到点由定时任务把 `revoked_at` 打上（序号 32），查询只看
--   「未收回 + 已生效 + 未过期」，所以「到期」与「手动收回」走同一个判定，不会两套逻辑打架。
-- 同一 (用户, 角色, 部门) 只有一条：重新授权复用该行（改有效期、清 revoked_at），
-- 避免同一授权在库里留下多条互相矛盾的记录。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sys_role_scope` (
  `id`               bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id`          bigint unsigned NOT NULL COMMENT '被授权的用户',
  `role_id`          bigint unsigned NOT NULL COMMENT '在该作用域内生效的角色',
  `dept_id`          bigint unsigned NOT NULL COMMENT '作用域：部门ID',
  `valid_from`       datetime     NULL COMMENT '生效开始(空=立即生效)',
  `valid_to`         datetime     NULL COMMENT '生效截止(空=长期有效)',
  `revoked_at`       datetime     NULL COMMENT '收回时间(空=未收回)，到期任务也写这里',
  `reason`           varchar(255) NOT NULL DEFAULT '' COMMENT '授权理由',
  `revoke_reason`    varchar(255) NOT NULL DEFAULT '' COMMENT '收回/到期原因',
  `granted_by`       bigint unsigned NOT NULL DEFAULT 0 COMMENT '授予人ID',
  `granted_by_name`  varchar(64)  NOT NULL DEFAULT '' COMMENT '授予人快照',
  `create_time`      datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time`      datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_role_dept` (`user_id`, `role_id`, `dept_id`),
  KEY `idx_user_valid` (`user_id`, `valid_to`),
  KEY `idx_role` (`role_id`),
  CONSTRAINT `ck_role_scope_period` CHECK (`valid_to` IS NULL OR `valid_from` IS NULL OR `valid_to` > `valid_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='作用域授权(用户×角色×部门, 可带有效期)';
