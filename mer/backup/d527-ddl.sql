-- D-527 G8 会员（0 元试运营，test 库）
-- 幂等：CREATE TABLE IF NOT EXISTS；回滚见文件末尾 DROP。
-- 红线：不写原生 member_status / is_svip / 店铺会员价格体系。

CREATE TABLE IF NOT EXISTS `eb_meishida_member_plan` (
  `plan_id` int unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(16) NOT NULL DEFAULT 'buyer' COMMENT 'buyer/merchant',
  `name` varchar(64) NOT NULL DEFAULT '',
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `duration_days` int unsigned NOT NULL DEFAULT 30,
  `rights_json` text,
  `status` tinyint NOT NULL DEFAULT 1,
  `sort` int NOT NULL DEFAULT 0,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`plan_id`),
  KEY `idx_type_status` (`type`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达会员方案（G8）';

CREATE TABLE IF NOT EXISTS `eb_meishida_member_user` (
  `member_id` int unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(16) NOT NULL DEFAULT 'buyer' COMMENT 'buyer/merchant',
  `target_id` int unsigned NOT NULL DEFAULT 0 COMMENT '买家 uid / 商家 mer_id',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '操作人 uid',
  `mer_id` int unsigned NOT NULL DEFAULT 0,
  `plan_id` int unsigned NOT NULL DEFAULT 0,
  `start_time` datetime DEFAULT NULL,
  `end_time` datetime DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'free',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1 有效 / 2 已过期 / 0 停用',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`member_id`),
  UNIQUE KEY `uk_type_target` (`type`, `target_id`),
  KEY `idx_end` (`end_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达会员（G8）';

CREATE TABLE IF NOT EXISTS `eb_meishida_member_rights_log` (
  `log_id` int unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(16) NOT NULL DEFAULT 'buyer',
  `target_id` int unsigned NOT NULL DEFAULT 0,
  `right_type` varchar(32) NOT NULL DEFAULT '',
  `value` varchar(64) NOT NULL DEFAULT '',
  `period` char(7) NOT NULL DEFAULT '' COMMENT 'YYYY-MM，月包用',
  `status` tinyint NOT NULL DEFAULT 1,
  `expire_time` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  PRIMARY KEY (`log_id`),
  KEY `idx_target_right` (`type`, `target_id`, `right_type`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达会员权益流水（G8）';

-- 回滚（确认无数据或已备份后执行）：
-- DROP TABLE IF EXISTS `eb_meishida_member_rights_log`;
-- DROP TABLE IF EXISTS `eb_meishida_member_user`;
-- DROP TABLE IF EXISTS `eb_meishida_member_plan`;
