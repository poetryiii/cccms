-- =============================================================================
-- 下线 sys_config.source
--
-- 唯一配置源落地后该列只剩恒量写入：ConfigSyncer 恒写 'db'，没有任何读取分支
-- （配置能否修改只看 admin_only）。声明侧的 env / env_or_db 校验也一并移除，
-- 这条列不再承载任何语义。
--
-- 时间戳取 @schema-baseline 的值（20261118210000）：
--   · 全新库：schema.sql 已不再建该列，本迁移被基线登记为已执行、不重放；
--   · 已部署库：重放本迁移，把历史列删掉。
--
-- 幂等性：列已不存在会报 1091；确认结构已对齐后用
--   `php webman cccms:db-migrate --ack=cccms/20261118210000_drop_config_source` 登记。
-- =============================================================================

-- @up
ALTER TABLE `sys_config` DROP COLUMN `source`;

-- @down
ALTER TABLE `sys_config` ADD COLUMN `source` varchar(16) NOT NULL DEFAULT 'db' COMMENT '值来源策略（已废弃）' AFTER `type`;
