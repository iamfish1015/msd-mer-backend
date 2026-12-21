-- D-787 卖家自定义运费（生效配置 + 平台审核）
-- 执行库：simadongpin_mer（prod）/ simadongpin_mer_test（test）
CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_freight` (
  `mer_id` int unsigned NOT NULL COMMENT '商户ID',
  `free_min_qty` int NOT NULL DEFAULT '2' COMMENT '满多少件免运费',
  `first_price` decimal(8,2) NOT NULL DEFAULT '3.00' COMMENT '未满免邮件数时每件运费',
  `status` tinyint NOT NULL DEFAULT '1',
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`mer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达商户运费生效配置';

CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_freight_change` (
  `change_id` int unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT '0',
  `uid` int unsigned NOT NULL DEFAULT '0',
  `payload` text,
  `snapshot` text,
  `status` tinyint NOT NULL DEFAULT '0' COMMENT '0待审 1通过 2驳回 3撤回',
  `read_status` tinyint NOT NULL DEFAULT '0',
  `fail_msg` varchar(255) NOT NULL DEFAULT '',
  `auditor` varchar(64) NOT NULL DEFAULT '',
  `audit_time` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`change_id`),
  KEY `idx_mer_status` (`mer_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达商户运费修改审核';
