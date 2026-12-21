-- D-518 G6 佣金月结明细（test 库）
-- 幂等：CREATE TABLE IF NOT EXISTS；回滚见文件末尾 DROP。
-- 口径：一级 3%，基数=订单实付-运费；确认收货（store_order_status.change_type=take）所在月；
--       有售后/退款、自购、同手机号、同 openid、同收货手机号 → status=2 排除，不入账。

CREATE TABLE IF NOT EXISTS `eb_meishida_brokerage_settle` (
  `settle_id` int unsigned NOT NULL AUTO_INCREMENT,
  `batch_no` varchar(32) NOT NULL DEFAULT '' COMMENT '月结批次号',
  `order_id` int unsigned NOT NULL COMMENT '订单 ID（唯一，防重复结算）',
  `order_sn` varchar(64) NOT NULL DEFAULT '',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '买家 uid',
  `spread_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '邀请人 uid',
  `staff_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '业务员 uid（同 spread_uid，便于看板）',
  `mer_id` int unsigned NOT NULL DEFAULT 0,
  `base_amount` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '计佣基数=实付-运费',
  `rate` decimal(6,4) NOT NULL DEFAULT 0.0300,
  `commission` decimal(10,2) NOT NULL DEFAULT 0.00,
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0 待入账 / 1 已入账 / 2 排除',
  `reason` varchar(128) NOT NULL DEFAULT '' COMMENT '排除原因',
  `settle_month` char(7) NOT NULL DEFAULT '' COMMENT 'YYYY-MM',
  `take_time` datetime DEFAULT NULL COMMENT '确认收货时间',
  `settle_time` datetime DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`settle_id`),
  UNIQUE KEY `uk_order` (`order_id`),
  KEY `idx_staff_month` (`staff_uid`, `settle_month`),
  KEY `idx_mer_month` (`mer_id`, `settle_month`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达佣金月结明细（G6）';

-- 回滚（确认无数据或已备份后执行）：
-- DROP TABLE IF EXISTS `eb_meishida_brokerage_settle`;
