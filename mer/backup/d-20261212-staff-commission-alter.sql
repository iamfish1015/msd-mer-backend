-- =====================================================================
-- D-20261212 商户销售员提成引擎 · 存量表 ALTER（必需 2 处 + 推荐 1 处）
-- 依据：《商户销售员体系-现状与设计.md》v2.0 §3.3
-- 幂等：每个 ADD COLUMN / ADD KEY 先查 information_schema，已存在则跳过
--       （MySQL 8.0 无 ADD COLUMN IF NOT EXISTS，故用 PREPARE 动态 SQL）。
-- 只写不执行：执行顺序 00 备份 → 01 建表 → 02 本文件 → 03 seed → 04 清理 → 代码发布。
-- =====================================================================
--
-- 【00 备份（执行前必做）】
--   mysqldump -h<host> -u<user> -p --single-transaction simadongpin_mer \
--     eb_meishida_withdraw eb_meishida_profit_batch eb_meishida_order_profit \
--     > /root/backup/staff-commission-alter-pre-$(date +%Y%m%d%H%M).sql
--
-- 【执行顺序说明】
--   02-1 withdraw.wallet_type  ：必需（提现区分商户销售员钱包）
--   02-2 profit_batch 4 列     ：必需（商户结算单扣减提成 / 净留 / 结转）
--   02-3 order_profit.staff_uid：推荐（支付时锁定归属销售员，避免 T+N 前改绑影响在途单）
--                               代码已做「列存在才读写」探测，未执行也能跑，只是退化为
--                               「确认收货时按当前归属」计算。
--   未采用（本版不做 DDL）：
--     * eb_meishida_merchant_staff.is_salesman —— 销售员身份改由「本店提成率配置 status=1」判定，
--       避免身份列与配置双写不一致；如后续要做显式身份位，另起迁移。
--     * eb_meishida_merchant_staff_profit.ratio 语义由「占商户所得%」改为「按订单毛利%」，
--       仅改表注释/文案即可，不需要 DDL（生产该表 0 行，无数据迁移）。
-- =====================================================================

-- ---------------------------------------------------------------------
-- 02-1 提现表加钱包类型（必需）
--   source 保留兼容取值（reward/profit/staff），wallet_type 区分资金池：
--     reward -> reward / profit -> profit / staff -> merchant_staff
--   历史行回填 wallet_type = source（reward/profit 一一对应）。
-- ---------------------------------------------------------------------
SET @db := DATABASE();

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'eb_meishida_withdraw' AND COLUMN_NAME = 'wallet_type');
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `eb_meishida_withdraw` ADD COLUMN `wallet_type` varchar(32) NOT NULL DEFAULT ''profit'' COMMENT ''钱包类型 profit=平台角色分润 reward=推广奖励 merchant_staff=商户销售员提成'' AFTER `source`',
  'SELECT ''skip 02-1: eb_meishida_withdraw.wallet_type 已存在'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'eb_meishida_withdraw' AND INDEX_NAME = 'idx_uid_wallet_status');
SET @sql := IF(@idx_exists = 0,
  'ALTER TABLE `eb_meishida_withdraw` ADD KEY `idx_uid_wallet_status` (`uid`,`wallet_type`,`status`)',
  'SELECT ''skip 02-1: idx_uid_wallet_status 已存在'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 历史行回填（幂等：只回填仍为默认值且 source 明确的行）
UPDATE `eb_meishida_withdraw`
SET `wallet_type` = `source`
WHERE `source` IN ('reward','profit')
  AND (`wallet_type` = 'profit' OR `wallet_type` = '');
-- 说明：source=reward 的历史行会被回填为 wallet_type='reward'；
--       source=profit 的历史行保持 wallet_type='profit'。执行后核对：

SET @bad := (SELECT COUNT(*) FROM `eb_meishida_withdraw`
  WHERE `source` IN ('reward','profit') AND `wallet_type` <> `source`);
SELECT @bad AS wallet_type_backfill_mismatch;  -- 期望 0
SELECT `wallet_type`, COUNT(*) AS rows_cnt FROM `eb_meishida_withdraw` GROUP BY `wallet_type`;

-- ---------------------------------------------------------------------
-- 02-2 商户结算单加提成扣减字段（必需）
--    merchant_net_amount = merchant_amount − staff_commission_amount + carry_in_amount
--    本期为负时：merchant_net_amount=0，差额外 carry_out_amount（负数结转下期）。
-- ---------------------------------------------------------------------
SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'eb_meishida_profit_batch' AND COLUMN_NAME = 'staff_commission_amount');
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `eb_meishida_profit_batch`
     ADD COLUMN `staff_commission_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT ''本期销售员提成合计（从商户留存扣减）'' AFTER `merchant_amount`,
     ADD COLUMN `carry_in_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT ''上期结转（负数=待扣）'' AFTER `staff_commission_amount`,
     ADD COLUMN `merchant_net_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT ''商户净留=留存-提成+结转（不足为0）'' AFTER `carry_in_amount`,
     ADD COLUMN `carry_out_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT ''结转下期（负数=本期不足，下期抵扣）'' AFTER `merchant_net_amount`',
  'SELECT ''skip 02-2: eb_meishida_profit_batch 提成扣减 4 列已存在'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------
-- 02-3 订单毛利快照加销售员归属（推荐，非阻塞；代码已列探测）
--    支付时刻锁定「当时」的客户归属销售员，确认收货时按快照算提成，
--    保护期外改绑不影响在途订单。
-- ---------------------------------------------------------------------
SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'eb_meishida_order_profit' AND COLUMN_NAME = 'staff_uid');
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `eb_meishida_order_profit` ADD COLUMN `staff_uid` int unsigned NOT NULL DEFAULT 0 COMMENT ''支付时客户归属的商户销售员 uid（0=无）'' AFTER `buyer_uid`',
  'SELECT ''skip 02-3: eb_meishida_order_profit.staff_uid 已存在'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'eb_meishida_order_profit' AND INDEX_NAME = 'idx_staff');
SET @sql := IF(@idx_exists = 0,
  'ALTER TABLE `eb_meishida_order_profit` ADD KEY `idx_staff` (`staff_uid`)',
  'SELECT ''skip 02-3: idx_staff 已存在'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 【02-9 执行后只读校验】
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'eb_meishida_withdraw'   AND COLUMN_NAME = 'wallet_type')
    OR (TABLE_NAME = 'eb_meishida_profit_batch' AND COLUMN_NAME IN
        ('staff_commission_amount','carry_in_amount','merchant_net_amount','carry_out_amount'))
    OR (TABLE_NAME = 'eb_meishida_order_profit' AND COLUMN_NAME = 'staff_uid'))
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- =====================================================================
-- 回滚（确认无提成/结算数据依赖后执行；先恢复 00 备份更稳）
-- =====================================================================
-- ALTER TABLE `eb_meishida_order_profit` DROP INDEX `idx_staff`, DROP COLUMN `staff_uid`;
-- ALTER TABLE `eb_meishida_profit_batch` DROP COLUMN `carry_out_amount`,
--   DROP COLUMN `merchant_net_amount`, DROP COLUMN `carry_in_amount`, DROP COLUMN `staff_commission_amount`;
-- ALTER TABLE `eb_meishida_withdraw` DROP INDEX `idx_uid_wallet_status`, DROP COLUMN `wallet_type`;
