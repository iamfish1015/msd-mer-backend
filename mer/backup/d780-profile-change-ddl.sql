-- D-780 店铺资料修改改为平台审核后生效（公测期按正式运营规则）
-- 执行库：simadongpin_mer（prod）/ simadongpin_mer_test（test）
CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_profile_change` (
  `change_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '申请ID',
  `mer_id` int unsigned NOT NULL DEFAULT '0' COMMENT '商户ID',
  `uid` int unsigned NOT NULL DEFAULT '0' COMMENT '提交人 uid',
  `payload` text COMMENT '申请修改内容 JSON',
  `snapshot` text COMMENT '提交时当前生效值 JSON',
  `status` tinyint NOT NULL DEFAULT '0' COMMENT '0待审 1通过 2驳回 3已撤回/已覆盖',
  `fail_msg` varchar(255) NOT NULL DEFAULT '' COMMENT '驳回原因/撤回说明',
  `auditor` varchar(64) NOT NULL DEFAULT '' COMMENT '审核人',
  `audit_time` datetime DEFAULT NULL COMMENT '审核时间',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`change_id`),
  KEY `idx_mer_status` (`mer_id`,`status`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达店铺资料变更审核';
