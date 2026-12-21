-- +----------------------------------------------------------------------
-- | D-508 阶段 7 G4 0 元拿样：活动与拿样记录 DDL（test 站）
-- | 幂等：CREATE TABLE IF NOT EXISTS；回滚见文件末尾注释
-- | 说明：
-- |   1) 只新增拿样活动/记录两张表，不改原生商品/订单/用户表；
-- |   2) 拿样订单复用原生 store_order（activity_type=11 约定，D-509 落地）；
-- |   3) 额度按买家等级实时计算，quota_per_user>0 时作为活动级上限叠加；
-- |   4) 30 天抵扣窗口写 record.expire_time，抵扣订单号写 deduct_order_id。
-- +----------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `eb_meishida_sample_activity` (
  `sample_activity_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '活动ID',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商家ID',
  `product_id` int unsigned NOT NULL DEFAULT 0 COMMENT '基础商品ID',
  `sku_unique` char(12) NOT NULL DEFAULT '' COMMENT 'SKU unique，空=商品默认SKU',
  `sample_price` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '拿样价，0=0元拿样',
  `free_shipping` tinyint(1) NOT NULL DEFAULT 0 COMMENT '是否包邮',
  `quota_per_user` int unsigned NOT NULL DEFAULT 0 COMMENT '每用户每月额度上限，0=按买家等级权益',
  `monthly_limit` int unsigned NOT NULL DEFAULT 1 COMMENT '同商品每用户每月限拿次数',
  `stock` int unsigned NOT NULL DEFAULT 0 COMMENT '拿样库存',
  `sold_count` int unsigned NOT NULL DEFAULT 0 COMMENT '已拿样数量',
  `start_time` datetime DEFAULT NULL COMMENT '开始时间',
  `end_time` datetime DEFAULT NULL COMMENT '结束时间',
  `status` tinyint(1) NOT NULL DEFAULT 0 COMMENT '0下架 1上架',
  `sort` int NOT NULL DEFAULT 0 COMMENT '排序',
  `is_del` tinyint(1) NOT NULL DEFAULT 0 COMMENT '软删',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`sample_activity_id`),
  KEY `idx_mer_status` (`mer_id`,`status`,`is_del`),
  KEY `idx_product` (`product_id`,`status`,`is_del`),
  KEY `idx_time` (`start_time`,`end_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达0元拿样活动';

CREATE TABLE IF NOT EXISTS `eb_meishida_sample_record` (
  `sample_record_id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '记录ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '买家UID',
  `activity_id` int unsigned NOT NULL DEFAULT 0 COMMENT '拿样活动ID',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商家ID',
  `product_id` int unsigned NOT NULL DEFAULT 0 COMMENT '基础商品ID',
  `sku_unique` char(12) NOT NULL DEFAULT '' COMMENT 'SKU unique',
  `order_id` int unsigned NOT NULL DEFAULT 0 COMMENT '拿样订单ID',
  `sample_fee` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '样品费快照',
  `deduct_order_id` int unsigned NOT NULL DEFAULT 0 COMMENT '抵扣订单ID',
  `deduct_price` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '已抵扣金额',
  `status` tinyint(1) NOT NULL DEFAULT 0 COMMENT '0待支付 1待发货 2已完成 3已抵扣 -1已取消',
  `expire_time` int unsigned NOT NULL DEFAULT 0 COMMENT '30天抵扣截止时间戳',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`sample_record_id`),
  KEY `idx_uid_activity` (`uid`,`activity_id`),
  KEY `idx_uid_product_time` (`uid`,`product_id`,`create_time`),
  KEY `idx_order` (`order_id`),
  KEY `idx_deduct` (`deduct_order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达拿样记录';

-- 回滚（按需执行）：
-- DROP TABLE IF EXISTS `eb_meishida_sample_record`;
-- DROP TABLE IF EXISTS `eb_meishida_sample_activity`;
