-- =====================================================================
-- D-428: A2 商家认证申请/审核（L1 主体 / L2 食品资质 / L3 冷链 / L4 实地）
-- 依据: docs/每食达v1.0-全量建设规划-20261121.md 第 1 节
-- 库  : simadongpin_mer_test
-- 回滚: DROP TABLE IF EXISTS `eb_meishida_merchant_cert`;
-- =====================================================================
CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_cert` (
  `cert_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '认证申请ID',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商户ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '提交人uid（商家管理员）',
  `apply_level` tinyint NOT NULL DEFAULT 1 COMMENT '申请等级 1主体 2食品资质 3冷链 4实地',
  `subject_type` tinyint NOT NULL DEFAULT 2 COMMENT '主体类型 1个体户 2企业',
  `materials` longtext NULL COMMENT '认证材料JSON（按等级白名单）',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '商家备注',
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0待审 1通过 2驳回',
  `fail_msg` varchar(255) NOT NULL DEFAULT '' COMMENT '驳回原因',
  `auditor` varchar(64) NOT NULL DEFAULT '' COMMENT '审核人',
  `audit_time` datetime DEFAULT NULL COMMENT '审核时间',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '提交时间',
  `update_time` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`cert_id`),
  KEY `idx_mer_status` (`mer_id`,`status`),
  KEY `idx_status` (`status`),
  KEY `idx_mer_level` (`mer_id`,`apply_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商家认证申请（A2）';
