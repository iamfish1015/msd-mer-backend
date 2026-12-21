-- D-403 担保交易两段式（D1/D4）：订单阶段字段（旁路加列，不动核心逻辑）
-- 阶段（msd_trade_stage，父子同义同步）：1=待卖家定价 2=待买家确认 3=已确认待支付 0=无需两段式（历史单）
-- 回滚段见文件末尾。
ALTER TABLE eb_store_group_order
  ADD COLUMN msd_trade_stage tinyint NOT NULL DEFAULT 0 COMMENT '每食达两段式阶段 0无需 1待卖家定价 2待买家确认 3已确认待支付',
  ADD COLUMN msd_stage_time int NOT NULL DEFAULT 0 COMMENT '阶段变更时间';

ALTER TABLE eb_store_order
  ADD COLUMN msd_trade_stage tinyint NOT NULL DEFAULT 0 COMMENT '每食达两段式阶段（与组单同步）',
  ADD COLUMN msd_quoted tinyint NOT NULL DEFAULT 0 COMMENT '卖家是否已定价 0否 1是',
  ADD COLUMN msd_seller_freight decimal(8,2) NOT NULL DEFAULT 0.00 COMMENT '卖家定运费',
  ADD COLUMN msd_extra_fee decimal(8,2) NOT NULL DEFAULT 0.00 COMMENT '卖家附加费（冷链/装卸等）',
  ADD COLUMN msd_quote_remark varchar(255) NOT NULL DEFAULT '' COMMENT '卖家定价说明',
  ADD COLUMN msd_stage_time int NOT NULL DEFAULT 0 COMMENT '阶段变更时间';

-- 回滚（执行前先备份；回滚=删除上述列）：
-- ALTER TABLE eb_store_group_order DROP COLUMN msd_trade_stage, DROP COLUMN msd_stage_time;
-- ALTER TABLE eb_store_order DROP COLUMN msd_trade_stage, DROP COLUMN msd_quoted,
--   DROP COLUMN msd_seller_freight, DROP COLUMN msd_extra_fee, DROP COLUMN msd_quote_remark, DROP COLUMN msd_stage_time;
