-- =============================================================================
-- 核心定时任务表达式归一化 · 分片上传清理（ChunkCleanTask）
--
-- 后台「定时任务」的周期下拉只有「每秒 / 每 N 秒 / 每 N 分钟 / 每 N 小时 /
-- 每天 / 每周 / 每月」，自定义表达式是给特殊场景用的。seed 里这条写的是
-- `0 30 * * * *`（每小时第 30 分），后台一打开就落到「自定义表达式」，
-- 既不利于阅读，也容易在编辑时被误改成别的频率。
--
--   0 30 * * * *  →  0 0 * * * *     每小时的第 30 分 → 每小时整点
--
-- 只更新「target + 旧表达式」同时匹配的行：管理员已手工改过表达式的行不覆盖
-- （旧值匹配不上，UPDATE 影响 0 行）；幂等，重放对数据无副作用（全新库此时
-- seed 还没插入，也影响 0 行）。频率不变，只有执行相位从第 30 分移到整点。
-- =============================================================================

-- @up
UPDATE `sys_crontab` SET `expression` = '0 0 * * * *', `update_time` = NOW()
 WHERE `target` = 'plugin\\cccms\\command\\task\\ChunkCleanTask' AND `expression` = '0 30 * * * *';

-- @down
UPDATE `sys_crontab` SET `expression` = '0 30 * * * *', `update_time` = NOW()
 WHERE `target` = 'plugin\\cccms\\command\\task\\ChunkCleanTask' AND `expression` = '0 0 * * * *';
