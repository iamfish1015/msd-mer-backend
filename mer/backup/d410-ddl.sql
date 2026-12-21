-- D-410 RFQ 转订单（撮合订单，阶段 2 收官刀）
-- 状态：1 待买家确认 / 2 待支付 / 3 已关闭
-- 金额 = 报价单价 × 数量 + 报价运费（报价即含运费，转单后买家确认一次）
CREATE TABLE IF NOT EXISTS `eb_meishida_rfq_order` (
  `id` int NOT NULL AUTO_INCREMENT,
  `rfq_id` int NOT NULL DEFAULT 0 COMMENT '需求单ID',
  `quote_id` int NOT NULL DEFAULT 0 COMMENT '选中报价ID',
  `buyer_uid` int NOT NULL DEFAULT 0,
  `mer_id` int NOT NULL DEFAULT 0,
  `title` varchar(80) NOT NULL DEFAULT '' COMMENT '品名快照',
  `spec_desc` varchar(255) NOT NULL DEFAULT '',
  `qty` decimal(10,2) NOT NULL DEFAULT 0.00,
  `unit` varchar(10) NOT NULL DEFAULT '',
  `unit_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `freight` decimal(8,2) NOT NULL DEFAULT 0.00,
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1待买家确认 2待支付 3已关闭',
  `create_time` int NOT NULL DEFAULT 0,
  `confirm_time` int NOT NULL DEFAULT 0,
  `close_time` int NOT NULL DEFAULT 0,
  `is_del` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rfq` (`rfq_id`),
  KEY `idx_uid` (`buyer_uid`),
  KEY `idx_mer` (`mer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达撮合订单（RFQ 转订单，D-410）';

-- 回滚：DROP TABLE `eb_meishida_rfq_order`;
