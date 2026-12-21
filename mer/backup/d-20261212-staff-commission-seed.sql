-- =====================================================================
-- D-20261212 商户销售员提成引擎 · 平台参数 seed（eb_meishida_commission_config）
-- 依据：《商户销售员体系-现状与设计.md》v2.0 §3.4（8 条）
-- 幂等：INSERT ... ON DUPLICATE KEY UPDATE（config_key 唯一），重复执行安全。
-- 只写不执行。执行顺序：00 备份 → 01 建表 → 02 ALTER → 03 本文件 → 04 清理 → 代码发布。
-- 说明：本组参数会被后台「每食达 → 佣金/推广参数」页按 group_key 自动带出，
--       不需要新增后台菜单/前端路由；平台超管改值即生效（代码按 key 读取）。
--       百分比字段（percent）存小数：0.5000 = 50%，与 withdraw.fee_rate 口径一致。
-- =====================================================================

INSERT INTO `eb_meishida_commission_config`
  (`group_key`,`group_name`,`config_key`,`config_name`,`config_type`,
   `value`,`default_value`,`min_value`,`max_value`,`unit`,`sort`,`status`,`update_time`)
VALUES
  ('staff_commission','商户销售员提成','staff_commission.enabled','销售员提成总开关','switch',
   '1','1',0,1,'',1,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.max_ratio_of_retention','提成合计上限（占商户留存比例）','percent',
   '0.5000','0.5000',0.0000,1.0000,'%',2,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.audit_ratio_of_retention','提成转人工审核线（占商户留存比例）','percent',
   '0.4000','0.4000',0.0000,1.0000,'%',3,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.max_rate_per_staff','单销售员提成率硬上限（占订单毛利）','number',
   '30.0000','30.0000',0.0000,100.0000,'%',4,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.settle_delay_days','确认收货后生效天数 T+N','number',
   '7.0000','7.0000',0.0000,90.0000,'天',5,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.protect_days','客户归属保护期','number',
   '7.0000','7.0000',0.0000,365.0000,'天',6,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.self_deal_block','自购/亲属单拦截','switch',
   '1','1',0,1,'',7,1,NOW()),
  ('staff_commission','商户销售员提成','staff_commission.monthly_cap','单销售员月提成上限（0=不限）','number',
   '0.0000','0.0000',0.0000,1000000.0000,'元',8,1,NOW())
ON DUPLICATE KEY UPDATE
  `group_key`   = VALUES(`group_key`),
  `group_name`  = VALUES(`group_name`),
  `config_name` = VALUES(`config_name`),
  `config_type` = VALUES(`config_type`),
  `default_value` = VALUES(`default_value`),
  `min_value`   = VALUES(`min_value`),
  `max_value`   = VALUES(`max_value`),
  `unit`        = VALUES(`unit`),
  `sort`        = VALUES(`sort`),
  `status`      = 1,
  `update_time` = NOW();
-- 注意：不覆盖 `value`（运营已改过的值必须保留；本脚本只保证键存在与口径默认值）。
--       首次执行时 value 取自 INSERT 的默认值。

-- 【03-9 执行后只读校验（期望 8 行，group_key 全部 staff_commission）】
SELECT `config_key`,`config_name`,`config_type`,`value`,`default_value`,`min_value`,`max_value`,`unit`,`status`
FROM `eb_meishida_commission_config`
WHERE `group_key` = 'staff_commission'
ORDER BY `sort` ASC;
SELECT COUNT(*) AS staff_commission_keys FROM `eb_meishida_commission_config`
WHERE `group_key` = 'staff_commission';

-- =====================================================================
-- 回滚
-- =====================================================================
-- DELETE FROM `eb_meishida_commission_config` WHERE `config_key` LIKE 'staff_commission.%';
