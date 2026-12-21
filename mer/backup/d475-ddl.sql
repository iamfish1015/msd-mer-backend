-- +----------------------------------------------------------------------
-- | 每食达 D-475：采购商等级（阶段 5 / A3）
-- | 依据：docs/每食达v1.0-全量建设规划-20261121.md 第 2 节
-- | 口径：行为积分制 0–100，L0–L4；等级只给服务权益，绝不参与价格。
-- | 降级：季度评审，取消率 >15% 或纠纷成立 ≥2 次，降 1 级。
-- | 幂等：CREATE TABLE IF NOT EXISTS，可重复执行。
-- | 回滚：
-- |   DROP TABLE IF EXISTS eb_meishida_buyer_level_audit;
-- |   DROP TABLE IF EXISTS eb_meishida_buyer_level;
-- +----------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `eb_meishida_buyer_level` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '买家 uid',
  `score` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '行为积分 0–100',
  `level` tinyint unsigned NOT NULL DEFAULT 0 COMMENT 'L0–L4',
  `cert_score` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '认证分（客户类型已定档 +20，试行映射）',
  `pref_score` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '采购偏好 +5',
  `purchase_score` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '累计采购 10/25/40 取最高档',
  `fulfill_score` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '履约 15/20',
  `repurchase_score` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '复购 ≥3 次 +10',
  `total_purchase` decimal(12,2) unsigned NOT NULL DEFAULT 0.00 COMMENT '净采购额（实付-运费-已完成退款）',
  `paid_orders` int unsigned NOT NULL DEFAULT 0 COMMENT '有效已支付订单数（不含已退款）',
  `cancel_rate` decimal(5,2) unsigned NOT NULL DEFAULT 0.00 COMMENT '近 90 天取消率（%）',
  `dispute_count` int unsigned NOT NULL DEFAULT 0 COMMENT '纠纷成立次数（当前无平台仲裁，恒 0）',
  `quarter` varchar(8) NOT NULL DEFAULT '' COMMENT '评审季度，如 2026Q4',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_uid` (`uid`),
  KEY `idx_level` (`level`),
  KEY `idx_quarter` (`quarter`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达采购商等级快照（D-475，只给服务权益不碰价格）';

CREATE TABLE IF NOT EXISTS `eb_meishida_buyer_level_audit` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0,
  `from_level` tinyint NOT NULL DEFAULT -1 COMMENT '-1=首次写入',
  `to_level` tinyint unsigned NOT NULL DEFAULT 0,
  `score` tinyint unsigned NOT NULL DEFAULT 0,
  `quarter` varchar(8) NOT NULL DEFAULT '',
  `reason` varchar(64) NOT NULL DEFAULT '',
  `operator` varchar(32) NOT NULL DEFAULT 'cli',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_uid_time` (`uid`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达采购商等级变更审计（D-475）';
