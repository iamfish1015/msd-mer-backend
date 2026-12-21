-- D-782 店铺资料驳回消息已读标记（红点）
-- 执行库：simadongpin_mer（prod）/ simadongpin_mer_test（test）
ALTER TABLE `eb_meishida_merchant_profile_change`
  ADD COLUMN `read_status` tinyint NOT NULL DEFAULT '0' COMMENT '驳回已读 0否 1是' AFTER `status`;
