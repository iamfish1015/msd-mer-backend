-- +----------------------------------------------------------------------
-- | D-510 G4 拿样商家/平台配置：审核字段与审计表（test 站）
-- | 幂等：information_schema 缺列才 ALTER；审计表 IF NOT EXISTS
-- | 回滚：DROP TABLE / DROP COLUMN（见文件末尾注释）
-- +----------------------------------------------------------------------

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_activity` ADD COLUMN `audit_status` tinyint(1) NOT NULL DEFAULT 0 COMMENT ''0待审 1通过 -1拒绝'' AFTER `status`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_activity' AND COLUMN_NAME = 'audit_status'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_activity` ADD COLUMN `audit_remark` varchar(255) NOT NULL DEFAULT '''' COMMENT ''审核备注'' AFTER `audit_status`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_activity' AND COLUMN_NAME = 'audit_remark'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_activity` ADD COLUMN `audit_time` datetime DEFAULT NULL COMMENT ''审核时间'' AFTER `audit_remark`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_activity' AND COLUMN_NAME = 'audit_time'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_activity` ADD COLUMN `audit_admin_id` int unsigned NOT NULL DEFAULT 0 COMMENT ''审核管理员ID'' AFTER `audit_time`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_activity' AND COLUMN_NAME = 'audit_admin_id'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_record` ADD COLUMN `abuse_status` tinyint(1) NOT NULL DEFAULT 0 COMMENT ''0正常 1异常'' AFTER `status`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_record' AND COLUMN_NAME = 'abuse_status'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `eb_meishida_sample_record` ADD COLUMN `abuse_remark` varchar(255) NOT NULL DEFAULT '''' COMMENT ''异常备注'' AFTER `abuse_status`',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_sample_record' AND COLUMN_NAME = 'abuse_remark'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `eb_meishida_sample_audit` (
  `audit_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `activity_id` int unsigned NOT NULL DEFAULT 0 COMMENT '拿样活动ID',
  `action` varchar(20) NOT NULL DEFAULT '' COMMENT 'submit/approve/reject/toggle/abuse',
  `status` tinyint(1) NOT NULL DEFAULT 0 COMMENT '结果状态',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注',
  `admin_id` int unsigned NOT NULL DEFAULT 0 COMMENT '操作管理员',
  `create_time` datetime DEFAULT NULL,
  PRIMARY KEY (`audit_id`),
  KEY `idx_activity` (`activity_id`),
  KEY `idx_time` (`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达拿样活动审核日志';

-- 回滚（按需执行）：
-- DROP TABLE IF EXISTS `eb_meishida_sample_audit`;
-- ALTER TABLE `eb_meishida_sample_record` DROP COLUMN `abuse_remark`, DROP COLUMN `abuse_status`;
-- ALTER TABLE `eb_meishida_sample_activity` DROP COLUMN `audit_admin_id`, DROP COLUMN `audit_time`, DROP COLUMN `audit_remark`, DROP COLUMN `audit_status`;
