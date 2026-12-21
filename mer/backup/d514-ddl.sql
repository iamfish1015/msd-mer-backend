-- D-514 G5 积分兑换 DDL（test 站，幂等）
-- 说明：服务权益只落这两张表，不复用实物积分订单；券走 eb_store_coupon(type=10)。

CREATE TABLE IF NOT EXISTS `eb_meishida_points_goods` (
  `goods_id` int unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(32) NOT NULL COMMENT 'shipping_coupon/sample_priority',
  `name` varchar(64) NOT NULL,
  `cost_points` int unsigned NOT NULL DEFAULT '0',
  `stock` int NOT NULL DEFAULT '0',
  `exchange_limit` int unsigned NOT NULL DEFAULT '1' COMMENT '每人每月限兑，0=不限',
  `validity_days` int unsigned NOT NULL DEFAULT '30',
  `status` tinyint unsigned NOT NULL DEFAULT '1',
  `sort` int NOT NULL DEFAULT '0',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`goods_id`),
  KEY `type` (`type`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达积分权益商品';

CREATE TABLE IF NOT EXISTS `eb_meishida_points_exchange` (
  `exchange_id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT '0',
  `goods_id` int unsigned NOT NULL DEFAULT '0',
  `type` varchar(32) NOT NULL,
  `points` int unsigned NOT NULL DEFAULT '0',
  `status` tinyint NOT NULL DEFAULT '0' COMMENT '0待发放/1已发放/-1失败',
  `coupon_id` int unsigned NOT NULL DEFAULT '0',
  `right_expire_time` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`exchange_id`),
  KEY `uid` (`uid`),
  KEY `uid_type_status` (`uid`, `type`, `status`),
  KEY `create_time` (`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达积分兑换记录';

-- 回滚（确认无兑换数据后执行）：
-- DROP TABLE IF EXISTS `eb_meishida_points_exchange`;
-- DROP TABLE IF EXISTS `eb_meishida_points_goods`;
