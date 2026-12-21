-- =====================================================================
-- D-20261212 商户销售员提成引擎 · 建表（只新增，不改存量表）
-- 依据：《商户销售员体系-现状与设计.md》v2.0 §3.2（定稿）
-- 库：simadongpin_mer（前缀 eb_）  MySQL 8.0 / utf8mb4
-- 执行顺序：00 备份 → 01 本文件（建 4 表）→ 02 ALTER → 03 seed → 04 存量清理 → 代码发布
-- 幂等：全部 CREATE TABLE IF NOT EXISTS，重复执行安全。
-- 只写不执行：本文件仅随代码提交，实际执行需单独授权 + 先备份。
-- =====================================================================
--
-- 【00 备份（执行前必做，在数据库主机执行）】
--   mysqldump -h<host> -u<user> -p --single-transaction --routines --triggers \
--     simadongpin_mer \
--     eb_meishida_merchant_staff eb_meishida_merchant_staff_profit \
--     eb_meishida_withdraw eb_meishida_profit_batch eb_meishida_order_profit \
--     eb_meishida_commission_config eb_meishida_role_binding eb_meishida_invite_code \
--     > /root/backup/staff-commission-pre-$(date +%Y%m%d%H%M).sql
--
-- 【01-0 只读预检（确认无同名表/列，输出全部为 0 才继续）】
SELECT COUNT(*) AS staff_commission_tbl FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_staff_commission';
SELECT COUNT(*) AS staff_wallet_tbl FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_staff_wallet';
SELECT COUNT(*) AS staff_customer_tbl FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_staff_customer';
SELECT COUNT(*) AS staff_customer_log_tbl FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eb_meishida_staff_customer_log';
-- 备份基线行数（执行后对账用，提成链路全部为 0 行）
SELECT 'merchant_staff' AS tbl, COUNT(*) AS rows_cnt FROM `eb_meishida_merchant_staff`
UNION ALL SELECT 'merchant_staff_profit', COUNT(*) FROM `eb_meishida_merchant_staff_profit`
UNION ALL SELECT 'withdraw', COUNT(*) FROM `eb_meishida_withdraw`
UNION ALL SELECT 'profit_batch', COUNT(*) FROM `eb_meishida_profit_batch`
UNION ALL SELECT 'order_profit', COUNT(*) FROM `eb_meishida_order_profit`;

-- ---------------------------------------------------------------------
-- ① 销售员提成台账（核心表）
--    一单一行：UNIQUE(order_id, staff_uid) 为幂等键（staff_uid=0 也占一行，
--    用于「无归属/自购/无提成率/毛利≤0」的标记行，避免重复扫描）。
--    状态机：0待生效 → 1可提现 → 2已提现；3已冲正；4已作废。
--    退款重算：refunded_ratio/refunded_amount/last_refund_id 记录已冲正进度，
--    重复跑反冲任务不会重复扣钱。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `eb_meishida_staff_commission` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商户ID',
  `staff_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '销售员 uid（0=标记行：无归属/自购/无提成率）',
  `buyer_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '买家 uid',
  `order_id` int unsigned NOT NULL DEFAULT 0 COMMENT '订单ID',
  `order_sn` varchar(32) NOT NULL DEFAULT '' COMMENT '订单号（冗余，便于对账）',
  `profit_id` int unsigned NOT NULL DEFAULT 0 COMMENT 'eb_meishida_order_profit.id',
  `profit_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '订单毛利快照（=order_profit.profit_amount）',
  `merchant_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '商户留存快照（=order_profit.merchant_amount，提成资金来源）',
  `rate` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT '提成率%（按订单毛利，确认收货时快照）',
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '提成额（元，已按上限截断）',
  `cap_ratio` decimal(5,2) NOT NULL DEFAULT 50.00 COMMENT '平台上限比例%快照（提成合计≤留存×该比例）',
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0待生效 1可提现 2已提现 3已冲正 4已作废',
  `audit_status` tinyint NOT NULL DEFAULT 0 COMMENT '0正常 1待人工审核 2审核通过 3审核驳回',
  `confirm_time` datetime DEFAULT NULL COMMENT '确认收货时间（T+N 起算点）',
  `available_date` date DEFAULT NULL COMMENT '生效日 = date(confirm_time)+N 天',
  `settle_time` datetime DEFAULT NULL COMMENT '实际生效（T+N 任务入钱包）时间',
  `batch_id` int unsigned NOT NULL DEFAULT 0 COMMENT '所属商户结算单批次（扣减归属）',
  `wallet_id` int unsigned NOT NULL DEFAULT 0 COMMENT '入账钱包ID（staff_wallet.id）',
  `refunded_ratio` decimal(6,4) NOT NULL DEFAULT 0.0000 COMMENT '已退款冲正比例（0-1，幂等进度）',
  `refunded_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '已冲正金额（元）',
  `last_refund_id` int unsigned NOT NULL DEFAULT 0 COMMENT '最近一次冲正对应的退款单ID',
  `reversed_by` bigint unsigned NOT NULL DEFAULT 0 COMMENT '冲正来源行ID（0=非冲正）',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_staff` (`order_id`,`staff_uid`),
  KEY `idx_staff_status` (`staff_uid`,`status`),
  KEY `idx_mer_status_date` (`mer_id`,`status`,`available_date`),
  KEY `idx_order` (`order_id`),
  KEY `idx_batch` (`batch_id`),
  KEY `idx_confirm` (`status`,`confirm_time`),
  KEY `idx_audit` (`audit_status`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商户销售员提成台账（T+N 生效，独立于平台角色分润）';

-- ---------------------------------------------------------------------
-- ② 销售员独立钱包（与平台角色 profit 钱包、推广 reward 钱包分离）
--    available_amount 允许为负（已生效后发生退款→待扣回，下笔提成抵扣）。
--    提现占用口径与现有 reward/profit 一致：不搬钱包资金行，
--    可提现 = available_amount − 未结提现单(source=staff, status 0/1/2)金额。
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `eb_meishida_staff_wallet` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '销售员 uid',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '所属商户ID',
  `available_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '可用余额（可转负=待扣回）',
  `frozen_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '冻结（展示/对账保留；本期不搬动资金行）',
  `withdrawn_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计已提现',
  `total_income` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计提成入账',
  `total_reversed` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计冲正扣回',
  `last_income_time` datetime DEFAULT NULL COMMENT '最近入账时间',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_uid_mer` (`uid`,`mer_id`),
  KEY `idx_mer` (`mer_id`),
  KEY `idx_uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商户销售员独立提成钱包（与平台角色 profit 钱包分离）';

-- ---------------------------------------------------------------------
-- ③ 商户级客户归属（首次归因 + 保护期；跨商户按 mer_id 隔离）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `eb_meishida_staff_customer` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商户ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '客户（买家）uid',
  `staff_uid` int unsigned NOT NULL DEFAULT 0 COMMENT '归属销售员 uid',
  `source` varchar(16) NOT NULL DEFAULT 'code' COMMENT 'code=客户码 share=分享 manual=后台指派',
  `code_id` int unsigned NOT NULL DEFAULT 0 COMMENT '客户码ID（meishida_invite_code.code_id）',
  `bound_at` datetime DEFAULT NULL COMMENT '首次归因时间',
  `protect_until` datetime DEFAULT NULL COMMENT '保护期截止（首次归因+N天）',
  `last_order_time` datetime DEFAULT NULL COMMENT '最近下单时间',
  `order_count` int unsigned NOT NULL DEFAULT 0 COMMENT '累计订单数',
  `order_amount` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计订单金额',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1生效 2保护期外可改绑 3离职待移交 0停用',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mer_uid` (`mer_id`,`uid`),
  KEY `idx_staff_status` (`staff_uid`,`status`),
  KEY `idx_protect` (`protect_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商户销售员客户归属（首次归因+保护期，商户级隔离）';

-- ---------------------------------------------------------------------
-- ④ 客户归属变更流水（审计用，建议保留）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `eb_meishida_staff_customer_log` (
  `log_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT 0,
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '客户 uid',
  `from_staff_uid` int unsigned NOT NULL DEFAULT 0,
  `to_staff_uid` int unsigned NOT NULL DEFAULT 0,
  `action` varchar(16) NOT NULL DEFAULT 'bind' COMMENT 'bind/rebind/release/transfer',
  `operator_type` varchar(16) NOT NULL DEFAULT 'merchant' COMMENT 'merchant/platform/system',
  `operator_uid` int unsigned NOT NULL DEFAULT 0,
  `reason` varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime DEFAULT NULL,
  PRIMARY KEY (`log_id`),
  KEY `idx_mer_uid` (`mer_id`,`uid`),
  KEY `idx_staff` (`to_staff_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商户客户归属变更流水';

-- 【01-9 执行后只读校验（4 表存在、结构正确）】
SHOW TABLES LIKE 'eb_meishida_staff_commission';
SHOW TABLES LIKE 'eb_meishida_staff_wallet';
SHOW TABLES LIKE 'eb_meishida_staff_customer';
SHOW TABLES LIKE 'eb_meishida_staff_customer_log';
SHOW CREATE TABLE `eb_meishida_staff_commission`;
SHOW CREATE TABLE `eb_meishida_staff_wallet`;

-- =====================================================================
-- 回滚（01 仅新增表，无存量数据依赖；确认无提成数据后可整表删除）
-- =====================================================================
-- DROP TABLE IF EXISTS `eb_meishida_staff_customer_log`;
-- DROP TABLE IF EXISTS `eb_meishida_staff_customer`;
-- DROP TABLE IF EXISTS `eb_meishida_staff_wallet`;
-- DROP TABLE IF EXISTS `eb_meishida_staff_commission`;
