-- =============================================================================
-- 去多租户：删除租户列、租户索引与租户专属表
--
-- 背景：权限模型统一为 `DataScope`（超管 / 数据档位 / 部门 / 自定义规则），
-- 不再有「租户」这一层硬边界。代码侧的 `TenantContext`、租户管理接口、
-- 跨租户切换、配置覆盖层与灰度发布均已下线，本迁移把库结构对齐。
--
-- 每条 ALTER 都把「首列是 tenant_id 的唯一键」替换为去掉该列的新键
-- （`uk_tenant_xxx` → `uk_xxx`），否则唯一性会被恒为 0 的列稀释。
--
-- 时间戳取 @schema-baseline 的值（20261120180000）：
--   · 全新库：schema.sql 已不含租户结构，本迁移被基线登记为已执行、不重放；
--   · 已部署库：重放本迁移，把历史结构与索引删掉。
--
-- 幂等性与重放：一条 ALTER 只写一个动作（多动作是原子的，DROP INDEX 撞 1091 会让
--   同语句的 DROP COLUMN 一起不执行）。列/索引已不存在（1091）或同名已存在
--   （1060/1061）由 Migrator 判为「已对齐」自动跳过，所以重复执行会收敛到目标结构；
--   真失败（如唯一键撞 1062 重复数据）会停在 batch=0 断点，修完数据后执行
--   `php webman cccms:db-migrate --resume=cccms/20261120180000_drop_tenant` 重放。
-- =============================================================================

-- @up
DROP TABLE IF EXISTS `sys_tenant`;

DROP TABLE IF EXISTS `sys_tenant_quota`;

DROP TABLE IF EXISTS `sys_config_tenant`;

ALTER TABLE `sys_api_key`
  DROP INDEX `idx_tenant_user`;

ALTER TABLE `sys_api_key`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_user`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_user`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_role`
  DROP INDEX `uk_tenant_code`;

ALTER TABLE `sys_role`
  ADD UNIQUE KEY `uk_code` (`code`);

ALTER TABLE `sys_role`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_role`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_role_resource`
  DROP INDEX `uk_role_res`;

ALTER TABLE `sys_role_resource`
  ADD UNIQUE KEY `uk_role_res` (`role_id`, `resource_type`, `resource_id`);

ALTER TABLE `sys_role_resource`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_role_grant_log`
  DROP INDEX `idx_tenant_time`;

ALTER TABLE `sys_role_grant_log`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_dept`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_dept`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_post`
  DROP INDEX `uk_tenant_code`;

ALTER TABLE `sys_post`
  ADD UNIQUE KEY `uk_code` (`code`);

ALTER TABLE `sys_post`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_post`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_data_rule`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_data_rule`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_data_scope_table`
  DROP INDEX `uk_tenant_table`;

ALTER TABLE `sys_data_scope_table`
  ADD UNIQUE KEY `uk_table` (`table_name`);

ALTER TABLE `sys_data_scope_table`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_data_scope_table`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_category`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_category`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_dict_type`
  DROP INDEX `uk_tenant_type`;

ALTER TABLE `sys_dict_type`
  ADD UNIQUE KEY `uk_type` (`type`);

ALTER TABLE `sys_dict_type`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_dict_type`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_dict_data`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_dict_data`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_log`
  DROP INDEX `idx_tenant_id`;

ALTER TABLE `sys_log`
  DROP INDEX `idx_tenant_time`;

ALTER TABLE `sys_log`
  DROP INDEX `idx_tenant_status_time`;

ALTER TABLE `sys_log`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_log_client`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_log_client`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_approval`
  DROP INDEX `idx_tenant_status`;

ALTER TABLE `sys_approval`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_file`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_file`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_file_relation`
  DROP INDEX `idx_tenant_owner`;

ALTER TABLE `sys_file_relation`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_crontab`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_crontab`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_export_task`
  DROP INDEX `idx_tenant_status`;

ALTER TABLE `sys_export_task`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_notice`
  DROP INDEX `idx_tenant`;

ALTER TABLE `sys_notice`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_track_event`
  DROP INDEX `idx_tenant_time`;

ALTER TABLE `sys_track_event`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_change_log`
  DROP INDEX `idx_tenant_time`;

ALTER TABLE `sys_change_log`
  DROP COLUMN `tenant_id`;

ALTER TABLE `sys_role_scope`
  DROP INDEX `idx_tenant_dept`;

ALTER TABLE `sys_role_scope`
  DROP COLUMN `tenant_id`;

-- @down
CREATE TABLE IF NOT EXISTS `sys_tenant` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `name`        varchar(64)  NOT NULL COMMENT '租户名称',
  `code`        varchar(64)  NOT NULL COMMENT '租户标识(全局唯一)',
  `domain`      varchar(128) DEFAULT NULL COMMENT '自定义域名(小写,不含协议与端口,NULL=未绑定)',
  `contact`     varchar(64)  NOT NULL DEFAULT '' COMMENT '联系人',
  `phone`       varchar(32)  NOT NULL DEFAULT '' COMMENT '联系电话',
  `status`      tinyint      NOT NULL DEFAULT 1 COMMENT '状态 1启用 0禁用',
  `expire_at`   datetime     DEFAULT NULL COMMENT '到期时间(NULL=不过期)',
  `remark`      varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `delete_time` datetime     DEFAULT NULL COMMENT '删除时间(NULL=未删除)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  UNIQUE KEY `uk_domain` (`domain`),
  CONSTRAINT `ck_tenant_status` CHECK (`status` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='租户表';

CREATE TABLE IF NOT EXISTS `sys_tenant_quota` (
  `tenant_id`              bigint unsigned NOT NULL COMMENT '租户 id',
  `max_users`              int unsigned NOT NULL DEFAULT 0 COMMENT '最多账号数(0=不限)',
  `max_storage_bytes`      bigint unsigned NOT NULL DEFAULT 0 COMMENT '附件累计字节上限(0=不限)',
  `max_exports_per_day`    int unsigned NOT NULL DEFAULT 0 COMMENT '每日导出任务数(0=不限)',
  `remark`                 varchar(255) NOT NULL DEFAULT '',
  `create_time`            datetime DEFAULT CURRENT_TIMESTAMP,
  `update_time`            datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`tenant_id`),
  CONSTRAINT `ck_quota_users` CHECK (`max_users` <= 1000000),
  CONSTRAINT `ck_quota_exports` CHECK (`max_exports_per_day` <= 100000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='租户配额';

CREATE TABLE IF NOT EXISTS `sys_config_tenant` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id`   bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户 id（0=平台，正常不会出现）',
  `name`        varchar(64)  NOT NULL COMMENT '配置键（必须已在 sys_config 声明且启用）',
  `value`       text         COMMENT '租户覆盖值',
  `create_time` datetime     DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_name` (`tenant_id`, `name`),
  KEY `idx_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='租户配置覆盖值';

ALTER TABLE `sys_api_key`
  ADD KEY `idx_tenant_user` (`tenant_id`, `user_id`);

ALTER TABLE `sys_api_key`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_user`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_user`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_role`
  DROP INDEX `uk_code`;

ALTER TABLE `sys_role`
  ADD UNIQUE KEY `uk_tenant_code` (`tenant_id`, `code`);

ALTER TABLE `sys_role`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_role`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_role_resource`
  DROP INDEX `uk_role_res`;

ALTER TABLE `sys_role_resource`
  ADD UNIQUE KEY `uk_role_res` (`tenant_id`, `role_id`, `resource_type`, `resource_id`);

ALTER TABLE `sys_role_resource`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_role_grant_log`
  ADD KEY `idx_tenant_time` (`tenant_id`, `create_time`);

ALTER TABLE `sys_role_grant_log`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_dept`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_dept`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_post`
  DROP INDEX `uk_code`;

ALTER TABLE `sys_post`
  ADD UNIQUE KEY `uk_tenant_code` (`tenant_id`, `code`);

ALTER TABLE `sys_post`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_post`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_data_rule`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_data_rule`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_data_scope_table`
  DROP INDEX `uk_table`;

ALTER TABLE `sys_data_scope_table`
  ADD UNIQUE KEY `uk_tenant_table` (`tenant_id`, `table_name`);

ALTER TABLE `sys_data_scope_table`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_data_scope_table`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_category`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_category`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_dict_type`
  DROP INDEX `uk_type`;

ALTER TABLE `sys_dict_type`
  ADD UNIQUE KEY `uk_tenant_type` (`tenant_id`, `type`);

ALTER TABLE `sys_dict_type`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_dict_type`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_dict_data`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_dict_data`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_log`
  ADD KEY `idx_tenant_id` (`tenant_id`, `id`);

ALTER TABLE `sys_log`
  ADD KEY `idx_tenant_time` (`tenant_id`, `create_time`);

ALTER TABLE `sys_log`
  ADD KEY `idx_tenant_status_time` (`tenant_id`, `status`, `create_time`);

ALTER TABLE `sys_log`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_log_client`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_log_client`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_approval`
  ADD KEY `idx_tenant_status` (`tenant_id`, `status`, `id`);

ALTER TABLE `sys_approval`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_file`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_file`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_file_relation`
  ADD KEY `idx_tenant_owner` (`tenant_id`, `owner_type`, `owner_id`);

ALTER TABLE `sys_file_relation`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_crontab`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_crontab`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_export_task`
  ADD KEY `idx_tenant_status` (`tenant_id`, `status`);

ALTER TABLE `sys_export_task`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_notice`
  ADD KEY `idx_tenant` (`tenant_id`);

ALTER TABLE `sys_notice`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_track_event`
  ADD KEY `idx_tenant_time` (`tenant_id`, `create_time`);

ALTER TABLE `sys_track_event`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_change_log`
  ADD KEY `idx_tenant_time` (`tenant_id`, `create_time`);

ALTER TABLE `sys_change_log`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';

ALTER TABLE `sys_role_scope`
  ADD KEY `idx_tenant_dept` (`tenant_id`, `dept_id`);

ALTER TABLE `sys_role_scope`
  ADD COLUMN `tenant_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '租户ID(0=平台/历史数据)';
