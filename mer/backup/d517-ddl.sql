-- D-517 G6 邀请码 + 绑定（test 库）
-- 幂等：CREATE TABLE IF NOT EXISTS；回滚见文件末尾 DROP。
-- 说明：佣金结算明细表在 D-518 建（eb_meishida_brokerage_settle）。

CREATE TABLE IF NOT EXISTS `eb_meishida_invite_code` (
  `code_id` int unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(16) NOT NULL COMMENT '邀请码（大写字母+数字，唯一）',
  `staff_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '邀请人 uid（商家管理员/业务员）',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '所属商家',
  `max_uses` int unsigned NOT NULL DEFAULT 0 COMMENT '可用次数，0=不限',
  `used_count` int unsigned NOT NULL DEFAULT 0 COMMENT '已绑定次数',
  `start_time` datetime DEFAULT NULL,
  `end_time` datetime DEFAULT NULL,
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1 启用 / 0 停用',
  `create_type` varchar(16) NOT NULL DEFAULT 'merchant' COMMENT 'merchant/admin',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`code_id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_staff` (`staff_uid`),
  KEY `idx_mer` (`mer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达邀请码（G6）';

CREATE TABLE IF NOT EXISTS `eb_meishida_invite_bind` (
  `bind_id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL COMMENT '被邀请人 uid',
  `code_id` int unsigned NOT NULL DEFAULT 0,
  `staff_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '邀请人 uid',
  `mer_id` int unsigned NOT NULL DEFAULT 0,
  `first_order_id` int unsigned NOT NULL DEFAULT 0,
  `reward_status` tinyint NOT NULL DEFAULT 0 COMMENT '0 待首单 / 1 已发 / 2 不发',
  `reward_inviter_points` int unsigned NOT NULL DEFAULT 0,
  `reward_invitee_points` int unsigned NOT NULL DEFAULT 0,
  `bind_time` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`bind_id`),
  UNIQUE KEY `uk_uid` (`uid`),
  KEY `idx_staff` (`staff_uid`),
  KEY `idx_mer` (`mer_id`),
  KEY `idx_code` (`code_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达邀请绑定与首单奖励（G6）';

-- 回滚（确认无数据或已备份后执行）：
-- DROP TABLE IF EXISTS `eb_meishida_invite_bind`;
-- DROP TABLE IF EXISTS `eb_meishida_invite_code`;
