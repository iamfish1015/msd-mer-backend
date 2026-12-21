-- =====================================================================
-- D-452: 站内审核通知（入驻/认证结果）
-- 库  : simadongpin_mer_test
-- 回滚: DROP TABLE IF EXISTS `eb_meishida_notice`;
-- =====================================================================
CREATE TABLE IF NOT EXISTS `eb_meishida_notice` (
  `notice_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '通知ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '接收人uid',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '关联商户ID（入驻驳回前为0）',
  `type` varchar(16) NOT NULL DEFAULT '' COMMENT '类型 apply入驻 cert认证',
  `title` varchar(64) NOT NULL DEFAULT '' COMMENT '标题',
  `content` varchar(255) NOT NULL DEFAULT '' COMMENT '正文',
  `status` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '0未读 1已读',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间',
  PRIMARY KEY (`notice_id`),
  KEY `idx_uid_status` (`uid`,`status`),
  KEY `idx_uid_time` (`uid`,`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-站内通知（D-452）';
