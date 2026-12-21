-- =====================================================================
-- D-431: B1 店铺主页增强 · 冷链能力字段 + 演示态
-- 依据: docs/每食达v1.0-全量建设规划-20261121.md B1
-- 库  : simadongpin_mer_test
-- 说明: 冷库容量/冷链车数量由运营在后台维护（B6），本刀只负责展示。
-- 回滚:
--   UPDATE eb_meishida_merchant_ext SET cert_level=2 WHERE mer_id=3;
--   ALTER TABLE eb_meishida_merchant_ext
--     DROP COLUMN cold_truck_num, DROP COLUMN cold_storage_capacity;
-- =====================================================================
ALTER TABLE `eb_meishida_merchant_ext`
  ADD COLUMN `cold_storage_capacity` varchar(64) NOT NULL DEFAULT '' COMMENT '冷库容量（运营填写，如 800吨）' AFTER `site_verified`,
  ADD COLUMN `cold_truck_num` int unsigned NOT NULL DEFAULT 0 COMMENT '冷链车数量（运营填写）' AFTER `cold_storage_capacity`;

-- 演示态：mer3 升级 L3 冷链并补冷链能力（与 D-392 演示态同口径，运营可覆盖）
UPDATE `eb_meishida_merchant_ext`
   SET `cert_level`=3, `cold_storage_capacity`='800吨', `cold_truck_num`=4,
       `update_time`=UNIX_TIMESTAMP()
 WHERE `mer_id`=3;

SELECT 'ext_cols' chk, COUNT(*) v FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext';
SELECT 'demo_cold' chk, mer_id, cert_level, cold_storage_capacity, cold_truck_num
  FROM eb_meishida_merchant_ext WHERE mer_id IN (2,3,4) ORDER BY mer_id;
