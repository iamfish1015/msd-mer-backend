-- =====================================================================
-- D-473: VIP 一期 · 线下保证金派生
-- 依据: docs/DECISIONS.md L590「P2 VIP 未自动派生」问题项
-- 口径: cert_level>=2 且 deposit_status=1(已缴) 且 deposit_amount>=5000
--       -> vip_flag=1（vip_source=1 自动派生）；不满足则自动派生行降为 0。
--       vip_source=2（运营手工）不受自动派生影响。
--       保证金真源 = 本表 deposit_status/deposit_amount（线下登记），
--       不改 eb_merchant.margin / is_margin（CRMEB 结算保证金语义，不伪造资金）。
-- 红线: D-042 会员功能不上线；vip_flag 仅作等级身份展示，不参与任何价格。
-- 幂等: 列存在则跳过（information_schema 判断 + PREPARE）。
-- 回滚: 见文件末尾回滚段。
-- =====================================================================

-- 1. ext 扩列（12 -> 16），列存在则跳过
SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `eb_meishida_merchant_ext` ADD COLUMN `vip_source` tinyint NOT NULL DEFAULT 0 COMMENT ''VIP来源: 0未派生 1自动派生 2手工'' AFTER `vip_since`',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext' AND COLUMN_NAME='vip_source');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `eb_meishida_merchant_ext` ADD COLUMN `vip_expire_at` int unsigned NOT NULL DEFAULT 0 COMMENT ''VIP到期时间(0=永久)'' AFTER `vip_source`',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext' AND COLUMN_NAME='vip_expire_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `eb_meishida_merchant_ext` ADD COLUMN `deposit_status` tinyint NOT NULL DEFAULT 0 COMMENT ''保证金状态: 0未登记 1已缴 2已退'' AFTER `vip_expire_at`',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext' AND COLUMN_NAME='deposit_status');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0,
  'ALTER TABLE `eb_meishida_merchant_ext` ADD COLUMN `deposit_amount` decimal(10,2) unsigned NOT NULL DEFAULT 0.00 COMMENT ''线下保证金金额(元)'' AFTER `deposit_status`',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext' AND COLUMN_NAME='deposit_amount');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. VIP 变更审计表
CREATE TABLE IF NOT EXISTS `eb_meishida_vip_audit` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商家ID',
  `from_vip` tinyint NOT NULL DEFAULT 0 COMMENT '变更前 vip_flag',
  `to_vip` tinyint NOT NULL DEFAULT 0 COMMENT '变更后 vip_flag',
  `vip_source` tinyint NOT NULL DEFAULT 0 COMMENT '来源: 0未派生 1自动派生 2手工',
  `deposit_status` tinyint NOT NULL DEFAULT 0 COMMENT '变更时保证金状态快照',
  `deposit_amount` decimal(10,2) unsigned NOT NULL DEFAULT 0.00 COMMENT '变更时保证金金额快照',
  `operator` varchar(32) NOT NULL DEFAULT '' COMMENT '操作人标识',
  `remark` varchar(200) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间（时间戳）',
  PRIMARY KEY (`id`),
  KEY `idx_mer_time` (`mer_id`, `create_time`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = '每食达 VIP 变更审计（D-473）';

-- 3. 存量 vip_flag=1 全部视为运营手工覆盖（D-392/431 演示态），排除在自动派生之外
UPDATE `eb_meishida_merchant_ext`
   SET `vip_source`=2
 WHERE `vip_flag`=1 AND `vip_source`=0;

-- 4. 断言
SELECT 'ext_cols' chk, COUNT(*) v FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext';
SELECT 'audit_table' chk, COUNT(*) v FROM information_schema.TABLES
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_vip_audit';
SELECT 'vip_source' chk, vip_source, COUNT(*) v FROM eb_meishida_merchant_ext GROUP BY vip_source;
SELECT 'deposit_default' chk, COUNT(*) v FROM eb_meishida_merchant_ext
 WHERE deposit_status=0 AND deposit_amount=0.00;
SELECT 'merchant_margin_untouched' chk, COUNT(*) total, SUM(is_margin=1) margin_set, SUM(margin) sum_margin
  FROM eb_merchant WHERE is_del=0;

-- =====================================================================
-- 回滚段（需要时手工执行）
-- =====================================================================
-- DROP TABLE IF EXISTS `eb_meishida_vip_audit`;
-- ALTER TABLE `eb_meishida_merchant_ext`
--   DROP COLUMN `deposit_amount`, DROP COLUMN `deposit_status`,
--   DROP COLUMN `vip_expire_at`, DROP COLUMN `vip_source`;
