-- D-794 行情场景热度日聚合
CREATE TABLE IF NOT EXISTS `eb_meishida_scene_heat` (
  `heat_id` int unsigned NOT NULL AUTO_INCREMENT,
  `stat_date` date NOT NULL,
  `scene_key` varchar(32) NOT NULL,
  `scene_name` varchar(64) NOT NULL DEFAULT '',
  `sale_heat` int NOT NULL DEFAULT 0 COMMENT '在售+上新',
  `purchase_heat` int NOT NULL DEFAULT 0 COMMENT '浏览PV+RFQ',
  `trade_heat` int NOT NULL DEFAULT 0 COMMENT '已支付件数',
  `sale_wow` decimal(8,2) NOT NULL DEFAULT 0,
  `purchase_wow` decimal(8,2) NOT NULL DEFAULT 0,
  `trade_wow` decimal(8,2) NOT NULL DEFAULT 0,
  `detail_json` text,
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`heat_id`),
  UNIQUE KEY `uk_date_scene` (`stat_date`,`scene_key`),
  KEY `idx_scene_date` (`scene_key`,`stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='每食达行情场景热度日聚合';
