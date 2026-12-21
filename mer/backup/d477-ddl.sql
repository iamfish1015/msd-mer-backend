-- +----------------------------------------------------------------------
-- | 每食达 D-477：商家客户跟进记录（阶段 5 / E3+E4）
-- | 用途：商家对访客/意向客户/老客户添加跟进记录（只读行为来自 eb_user_visit）。
-- | 红线：不复制买家手机号/真实姓名/地址；本表只存商家内部跟进文本。
-- | 幂等：CREATE TABLE IF NOT EXISTS；回滚 DROP TABLE。
-- +----------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `eb_meishida_customer_note` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商家ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '买家 uid',
  `content` varchar(500) NOT NULL DEFAULT '' COMMENT '跟进记录',
  `operator_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '记录人 uid（商家员工）',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_mer_uid_time` (`mer_id`, `uid`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='商家客户跟进记录（D-477 E3/E4）';
