-- D-406 售后理赔（货损 48h）：旁路表
-- 状态：1 待商家审核 / 2 已同意（待退款，随支付通道开通执行） / 3 已拒绝 / 4 已撤销
CREATE TABLE IF NOT EXISTS `eb_meishida_after_sale` (
  `id` int NOT NULL AUTO_INCREMENT,
  `order_id` int NOT NULL DEFAULT 0 COMMENT '子订单ID',
  `group_order_id` int NOT NULL DEFAULT 0 COMMENT '组单ID',
  `order_product_id` int NOT NULL DEFAULT 0 COMMENT '订单商品行ID（0=整单）',
  `uid` int NOT NULL DEFAULT 0 COMMENT '买家uid',
  `mer_id` int NOT NULL DEFAULT 0 COMMENT '商家ID',
  `type` tinyint NOT NULL DEFAULT 1 COMMENT '1货损 2少件 3其他',
  `qty` int NOT NULL DEFAULT 0 COMMENT '涉及件数',
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '申请理赔金额',
  `approved_amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '商家核定金额',
  `images` text COMMENT '凭证图片JSON数组',
  `reason` varchar(255) NOT NULL DEFAULT '' COMMENT '申请说明',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1待审核 2已同意 3已拒绝 4已撤销',
  `merchant_reply` varchar(255) NOT NULL DEFAULT '' COMMENT '商家回复',
  `create_time` int NOT NULL DEFAULT 0,
  `audit_time` int NOT NULL DEFAULT 0,
  `is_del` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`),
  KEY `idx_uid` (`uid`,`status`),
  KEY `idx_mer` (`mer_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达售后理赔单（D-406）';

-- 回滚：DROP TABLE `eb_meishida_after_sale`;
