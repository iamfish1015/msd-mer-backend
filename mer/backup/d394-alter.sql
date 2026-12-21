-- D-394: 个人店准入 · merchant_ext 加 subject_type 列
-- 依据: D-394 拍板（允许个体户，仅销售预包装食品备案即可开店）
-- 回滚: ALTER TABLE eb_meishida_merchant_ext DROP COLUMN subject_type;
ALTER TABLE `eb_meishida_merchant_ext`
  ADD COLUMN `subject_type` tinyint NOT NULL DEFAULT 2 COMMENT '主体类型: 1个体户 2企业' AFTER `mer_id`,
  ADD COLUMN `site_verified` tinyint NOT NULL DEFAULT 0 COMMENT '实地核验 0/1' AFTER `cert_verified_at`;

-- 现有 11 商家均为企业主体，默认 2 无需改；断言如下
SELECT 'ext_cols_after' chk, COUNT(*) v FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext';
SELECT 'subject_dist' chk, subject_type, COUNT(*) v FROM eb_meishida_merchant_ext GROUP BY subject_type;
SELECT 'vip_unchanged' chk, SUM(vip_flag=1) v, SUM(cert_level>=2) c2 FROM eb_meishida_merchant_ext;
