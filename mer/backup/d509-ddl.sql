-- +----------------------------------------------------------------------
-- | D-509 阶段 7 G4 0 元拿样：后端字段补齐（test 站）
-- | 幂等：先查 information_schema，缺列才 ALTER；可重复执行
-- | 回滚：ALTER TABLE ... DROP COLUMN ...
-- +----------------------------------------------------------------------

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_activity` ADD COLUMN `sample_product_id` int unsigned NOT NULL DEFAULT 0 COMMENT ''拿样商品副本ID'' AFTER `product_id`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_activity' AND COLUMN_NAME = 'sample_product_id'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_record` ADD COLUMN `deduct_coupon_user_id` int unsigned NOT NULL DEFAULT 0 COMMENT ''抵扣券用户券ID'' AFTER `deduct_price`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_record' AND COLUMN_NAME = 'deduct_coupon_user_id'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 回滚（按需执行）：
-- ALTER TABLE `eb_meishida_sample_record` DROP COLUMN `deduct_coupon_user_id`;
-- ALTER TABLE `eb_meishida_sample_activity` DROP COLUMN `sample_product_id`;
