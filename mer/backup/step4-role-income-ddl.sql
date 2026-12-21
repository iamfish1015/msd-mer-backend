-- 每食达 step4：角色收益账户 + 分润入账流水 + 提现来源拆分
-- 口径：来源仅两类，reward=推广奖励池（eb_meishida_reward），profit=订单分润（本表）
-- 幂等：CREATE TABLE IF NOT EXISTS；ALTER TABLE 只执行一次（执行前先核对列）。

CREATE TABLE IF NOT EXISTS `eb_meishida_role_income` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '角色用户 uid；0=未绑定待归属',
  `role_key` varchar(32) NOT NULL DEFAULT '' COMMENT 'province/city/service_provider/leader/salesman',
  `role_name` varchar(32) NOT NULL DEFAULT '',
  `income_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计入账',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1正常',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_uid_role` (`uid`,`role_key`),
  KEY `idx_role` (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达角色收益账户（step4）';

CREATE TABLE IF NOT EXISTS `eb_meishida_role_income_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '收益人 uid；0=未绑定待归属',
  `role_key` varchar(32) NOT NULL DEFAULT '',
  `role_name` varchar(32) NOT NULL DEFAULT '',
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `source_type` varchar(32) NOT NULL DEFAULT 'profit',
  `source_id` int unsigned NOT NULL DEFAULT 0 COMMENT '利润快照 id',
  `order_id` int unsigned NOT NULL DEFAULT 0,
  `batch_id` int unsigned NOT NULL DEFAULT 0,
  `batch_no` varchar(32) NOT NULL DEFAULT '',
  `mer_id` int unsigned NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1可用 3已冲正',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_role` (`order_id`,`role_key`),
  KEY `idx_uid_status` (`uid`,`status`),
  KEY `idx_batch` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达角色收益流水（step4）';

-- 仅执行一次；若列已存在会报 Duplicate column，可忽略。
ALTER TABLE `eb_meishida_withdraw`
  ADD COLUMN `source` varchar(16) NOT NULL DEFAULT 'reward' COMMENT '资金来源 reward/profit',
  ADD KEY `idx_uid_source_status` (`uid`,`source`,`status`);

-- 回滚（确认无数据或已备份后执行）：
-- DROP TABLE IF EXISTS `eb_meishida_role_income_log`;
-- DROP TABLE IF EXISTS `eb_meishida_role_income`;
-- ALTER TABLE `eb_meishida_withdraw` DROP COLUMN `source`, DROP KEY `idx_uid_source_status`;
