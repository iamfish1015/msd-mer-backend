-- D-789 区域合伙人结算打款流水
-- 执行库：simadongpin_mer（prod）/ simadongpin_mer_test（test）
CREATE TABLE IF NOT EXISTS `eb_meishida_region_payout` (
  `payout_id` int unsigned NOT NULL AUTO_INCREMENT,
  `partner_id` int unsigned NOT NULL DEFAULT '0',
  `bill_id` int unsigned NOT NULL DEFAULT '0',
  `uid` int unsigned NOT NULL DEFAULT '0',
  `amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `channel` varchar(16) NOT NULL DEFAULT 'manual' COMMENT 'wechat微信零钱 bank银行 manual其他',
  `transaction_no` varchar(64) NOT NULL DEFAULT '' COMMENT '打款流水号',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `operator_admin_id` int unsigned NOT NULL DEFAULT '0',
  `paid_at` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  PRIMARY KEY (`payout_id`),
  KEY `idx_partner` (`partner_id`),
  KEY `idx_bill` (`bill_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达区域合伙人结算打款流水';
