-- =============================================================================
-- 下线 sys_job.priority
--
-- 队列在 FIFO 改造后已完全不看该列：`JobQueue::reserve()` 只按 id 升序，
-- 字段只剩「调用方传了、写进去、没人读」的恒量写入（本库 465 行全为 0）。
-- 调用参数与三处业务传参同步删除，故整列下线。
--
-- 时间戳取 @schema-baseline 的值（20261118210000）：
--   · 全新库：schema.sql 已不再建该列，本迁移被基线登记为已执行、不重放；
--   · 已部署库：重放本迁移，把历史列删掉。
--
-- 幂等性：列已不存在会报 1091；确认结构已对齐后用
--   `php webman cccms:db-migrate --ack=cccms/20261118210000_drop_job_priority` 登记。
-- =============================================================================

-- @up
ALTER TABLE `sys_job` DROP COLUMN `priority`;

-- @down
ALTER TABLE `sys_job` ADD COLUMN `priority` tinyint NOT NULL DEFAULT 0 COMMENT '历史优先级，仅记录' AFTER `status`;
