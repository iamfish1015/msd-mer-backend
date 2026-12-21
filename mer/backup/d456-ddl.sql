-- =====================================================================
-- D-456: 人气榜周快照（商品榜 / 店铺榜）
-- 库  : simadongpin_mer_test
-- 回滚: DROP TABLE IF EXISTS `eb_meishida_rank_snapshot`;
-- =====================================================================
CREATE TABLE IF NOT EXISTS `eb_meishida_rank_snapshot` (
  `snapshot_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '快照ID',
  `period_type` varchar(10) NOT NULL DEFAULT 'week' COMMENT '周期类型',
  `period_key` varchar(20) NOT NULL DEFAULT '' COMMENT 'ISO 周，如 2026-W47',
  `rank_type` varchar(10) NOT NULL DEFAULT '' COMMENT 'product 商品榜 / shop 店铺榜',
  `rank_no` smallint unsigned NOT NULL DEFAULT 0 COMMENT '名次',
  `target_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商品ID或商户ID',
  `score` int unsigned NOT NULL DEFAULT 0 COMMENT '本周成交件数',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '快照生成时间',
  PRIMARY KEY (`snapshot_id`),
  UNIQUE KEY `uk_target` (`period_type`,`period_key`,`rank_type`,`target_id`),
  KEY `idx_lookup` (`period_type`,`period_key`,`rank_type`,`rank_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-人气榜周快照（D-456）';
