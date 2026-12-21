-- 每食达 P1：服务商/团长入驻申请（小程序申请 + 平台审核）
CREATE TABLE IF NOT EXISTS `eb_meishida_role_apply` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0,
  `role_key` varchar(32) NOT NULL DEFAULT '' COMMENT 'service_provider/leader',
  `real_name` varchar(50) NOT NULL DEFAULT '',
  `phone` varchar(20) NOT NULL DEFAULT '',
  `region` varchar(64) NOT NULL DEFAULT '' COMMENT '服务区域',
  `company` varchar(128) NOT NULL DEFAULT '' COMMENT '公司/团队',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0待审核 1通过 2驳回',
  `fail_msg` varchar(255) NOT NULL DEFAULT '',
  `audit_uid` int unsigned NOT NULL DEFAULT 0,
  `audit_time` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_uid` (`uid`),
  KEY `idx_status` (`status`),
  KEY `idx_role` (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达服务商/团长入驻申请';

-- 回滚：DROP TABLE IF EXISTS `eb_meishida_role_apply`;
