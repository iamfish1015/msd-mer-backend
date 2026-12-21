-- D-531 G9 限购规则表（幂等；回滚见文末 DROP）
-- 口径：商品级 + SKU 级；周期 none/day/month/activity；平台/商家多规则取严；
--       不建计数表，按已支付有效订单实时聚合；取消/全额退款（status=-1）自动回补。
CREATE TABLE IF NOT EXISTS `eb_meishida_purchase_limit` (
  `limit_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '规则ID',
  `scope` varchar(16) NOT NULL DEFAULT 'product' COMMENT '维度 product/sku',
  `source` varchar(16) NOT NULL DEFAULT 'platform' COMMENT '来源 platform/merchant',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商家ID，平台=0',
  `product_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商品ID',
  `sku` varchar(64) NOT NULL DEFAULT '' COMMENT 'SKU unique，空=商品级',
  `period_type` varchar(16) NOT NULL DEFAULT 'activity' COMMENT '周期 none/day/month/activity',
  `max_count` int unsigned NOT NULL DEFAULT 0 COMMENT '周期上限，0=不限',
  `once_max_count` int unsigned NOT NULL DEFAULT 0 COMMENT '每单上限，0=不限',
  `start_time` datetime DEFAULT NULL COMMENT '生效开始，空=立即',
  `end_time` datetime DEFAULT NULL COMMENT '生效结束，空=长期',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `remark` varchar(128) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`limit_id`),
  UNIQUE KEY `uk_rule` (`source`,`product_id`,`sku`,`period_type`),
  KEY `idx_product_status` (`product_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达 G9 限购规则';

-- 回滚：
-- DROP TABLE IF EXISTS `eb_meishida_purchase_limit`;
