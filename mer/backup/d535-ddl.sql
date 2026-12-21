-- D-535 G10 大促氛围：平台满减三表（幂等；回滚见文末 DROP）
-- 口径：
--   1) 仅普通商品（product_type=0）参与；拿样副本、秒杀/拼车/拿样等活动商品不参与；
--   2) 门槛与分摊基数 = 商品实付（不含运费，店铺券/商品券后的成交金额）；
--   3) 最高一档生效；与平台券互斥取金额大者，金额相等时满减生效（券保留）；
--   4) 单档减免 >5000 元需平台审批通过后才参与计算；
--   5) 订单落库写旁路快照，不改 store_order 核心字段；退款按快照分摊回补。
CREATE TABLE IF NOT EXISTS `eb_meishida_promotion` (
  `promotion_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '活动ID',
  `name` varchar(64) NOT NULL DEFAULT '' COMMENT '活动名称',
  `theme` varchar(32) NOT NULL DEFAULT '' COMMENT '主题标识',
  `banner` varchar(255) NOT NULL DEFAULT '' COMMENT '会场横幅',
  `color` varchar(16) NOT NULL DEFAULT '' COMMENT '主题色',
  `start_time` datetime DEFAULT NULL COMMENT '开始时间，空=立即',
  `end_time` datetime DEFAULT NULL COMMENT '结束时间，空=长期',
  `countdown_config` text COMMENT '倒计时配置JSON',
  `product_ids` text COMMENT '会场商品池，逗号分隔',
  `modules` text COMMENT '会场模块开关JSON：coupon/seckill/group/sample',
  `priority` int NOT NULL DEFAULT 0 COMMENT '多活动并行优先级，大者生效',
  `sort` int NOT NULL DEFAULT 0 COMMENT '排序',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `is_del` tinyint NOT NULL DEFAULT 0 COMMENT '1删除',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`promotion_id`),
  KEY `idx_status_time` (`status`,`start_time`,`end_time`),
  KEY `idx_priority` (`priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达 G10 大促活动';

CREATE TABLE IF NOT EXISTS `eb_meishida_promotion_discount` (
  `discount_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '档位ID',
  `promotion_id` int unsigned NOT NULL DEFAULT 0 COMMENT '活动ID',
  `threshold` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '门槛金额',
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '减免金额',
  `max_discount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '单档减免上限，0=不限',
  `priority` int NOT NULL DEFAULT 0 COMMENT '同门槛优先级',
  `approval_status` tinyint NOT NULL DEFAULT 0 COMMENT '0待审 1通过 2拒绝',
  `approver` varchar(64) NOT NULL DEFAULT '' COMMENT '审批人',
  `approve_time` datetime DEFAULT NULL COMMENT '审批时间',
  `reject_reason` varchar(255) NOT NULL DEFAULT '' COMMENT '拒绝原因',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `remark` varchar(128) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`discount_id`),
  KEY `idx_promotion_status` (`promotion_id`,`status`),
  KEY `idx_threshold` (`threshold`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达 G10 平台满减档位';

CREATE TABLE IF NOT EXISTS `eb_meishida_promotion_order` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '快照ID',
  `order_id` int unsigned NOT NULL DEFAULT 0 COMMENT '订单ID',
  `promotion_id` int unsigned NOT NULL DEFAULT 0 COMMENT '活动ID',
  `discount_id` int unsigned NOT NULL DEFAULT 0 COMMENT '档位ID',
  `threshold` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '命中门槛',
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '档位减免',
  `discount_amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '实际减免',
  `allocation_json` text COMMENT '按行分摊明细JSON',
  `coupon_compare` text COMMENT '券/满减取最优对比JSON',
  `refund_amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '已退款回补金额',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1有效 2已全额退款',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order` (`order_id`),
  KEY `idx_promotion` (`promotion_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达 G10 满减订单快照';

-- 回滚：
-- DROP TABLE IF EXISTS `eb_meishida_promotion_order`;
-- DROP TABLE IF EXISTS `eb_meishida_promotion_discount`;
-- DROP TABLE IF EXISTS `eb_meishida_promotion`;
