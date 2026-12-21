-- D-788 区域合伙人月度服务费对账单
-- 执行库：simadongpin_mer（prod）/ simadongpin_mer_test（test）
CREATE TABLE IF NOT EXISTS `eb_meishida_region_bill` (
  `bill_id` int unsigned NOT NULL AUTO_INCREMENT,
  `partner_id` int unsigned NOT NULL DEFAULT '0',
  `uid` int unsigned NOT NULL DEFAULT '0',
  `level` varchar(16) NOT NULL DEFAULT 'city',
  `region_name` varchar(64) NOT NULL DEFAULT '',
  `month` char(7) NOT NULL DEFAULT '' COMMENT 'YYYY-MM',
  `order_count` int NOT NULL DEFAULT '0',
  `gmv` decimal(12,2) NOT NULL DEFAULT '0.00',
  `fee_rate` decimal(6,4) NOT NULL DEFAULT '0.0000',
  `fee_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `partner_rate` decimal(6,4) NOT NULL DEFAULT '0.0000',
  `partner_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `status` tinyint NOT NULL DEFAULT '0' COMMENT '0待确认 1已确认',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`bill_id`),
  UNIQUE KEY `uk_partner_month` (`partner_id`,`month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达区域合伙人服务费对账单';
