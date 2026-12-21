-- D-486 每食达行情采集建表（test 站，D-485 口径落地）
-- 口径：产地价格 origin / 批发市场价格 wholesale / 电商批发价格 ecommerce
-- 回滚（按顺序）：
--   DROP TABLE IF EXISTS eb_meishida_market_heat;
--   DROP TABLE IF EXISTS eb_meishida_market_price;
--   DROP TABLE IF EXISTS eb_meishida_market_spec;
--   DROP TABLE IF EXISTS eb_meishida_market_cate;

-- 1. 行情品类映射（平台商品分类 → 行情看板品类；小龙虾聚合清水虾/调味虾两个二级分类）
CREATE TABLE IF NOT EXISTS `eb_meishida_market_cate` (
  `market_cate_id` int unsigned NOT NULL AUTO_INCREMENT,
  `cate_key` varchar(32) NOT NULL COMMENT '稳定键：basa/shrimp/...',
  `cate_name` varchar(64) NOT NULL COMMENT '行情品类名',
  `store_cate_ids` varchar(128) NOT NULL DEFAULT '' COMMENT '对应 eb_store_category 分类 id，逗号分隔',
  `unit_default` varchar(16) NOT NULL DEFAULT '元/斤',
  `sort` int NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1 启用 0 停用',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`market_cate_id`),
  UNIQUE KEY `uk_cate_key` (`cate_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='行情看板品类映射（D-486）';

-- 2. 规格字典（每个行情品类下的常用规格，录入时选择，避免手写漂移）
CREATE TABLE IF NOT EXISTS `eb_meishida_market_spec` (
  `spec_id` int unsigned NOT NULL AUTO_INCREMENT,
  `market_cate_id` int unsigned NOT NULL,
  `spec_name` varchar(64) NOT NULL COMMENT '规格名，如 0.7–1.0kg/尾、2.5kg×4包',
  `unit` varchar(16) NOT NULL DEFAULT '元/斤',
  `sort` int NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1,
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`spec_id`),
  UNIQUE KEY `uk_cate_spec` (`market_cate_id`, `spec_name`),
  KEY `idx_cate` (`market_cate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='行情规格字典（D-486）';

-- 3. 行情价格（三口径分列，一条 = 一品类 × 规格 × 地区/市场 × 日期）
CREATE TABLE IF NOT EXISTS `eb_meishida_market_price` (
  `price_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `price_type` varchar(32) NOT NULL COMMENT 'origin 产地 / wholesale 批发市场 / ecommerce 电商批发',
  `market_cate_id` int unsigned NOT NULL,
  `cate_name` varchar(64) NOT NULL DEFAULT '' COMMENT '品类名快照，防分类改名',
  `spec_id` int unsigned NOT NULL DEFAULT 0,
  `spec_name` varchar(64) NOT NULL DEFAULT '',
  `unit` varchar(16) NOT NULL DEFAULT '元/斤',
  `region` varchar(64) NOT NULL DEFAULT '' COMMENT '产地或市场所在城市',
  `market_code` varchar(64) NOT NULL DEFAULT '' COMMENT '市场/平台稳定编码，自采可填简称',
  `market_name` varchar(128) NOT NULL DEFAULT '' COMMENT '市场名或平台名',
  `price_main` decimal(12,2) NOT NULL COMMENT '主流价（不取平均、不造中间值）',
  `price_min` decimal(12,2) DEFAULT NULL,
  `price_max` decimal(12,2) DEFAULT NULL,
  `period_type` varchar(16) NOT NULL DEFAULT 'day' COMMENT 'day 日 / week 周',
  `price_date` date NOT NULL COMMENT '行情所属日期（非录入时间）',
  `source_type` varchar(16) NOT NULL DEFAULT 'self' COMMENT 'self 自采 / official 官方 / partner 合作方 / platform 平台内部',
  `source_url` varchar(255) NOT NULL DEFAULT '',
  `evidence_path` varchar(255) NOT NULL DEFAULT '' COMMENT '凭证/截图路径或说明',
  `collector` varchar(64) NOT NULL DEFAULT '',
  `sample_count` int unsigned NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1 有效 0 作废',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`price_id`),
  UNIQUE KEY `uk_price` (`price_type`, `market_cate_id`, `spec_name`, `region`, `market_code`, `price_date`),
  KEY `idx_cate_date` (`market_cate_id`, `price_date`),
  KEY `idx_type_date` (`price_type`, `price_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='行情价格三口径（D-486）';

-- 4. 行情热度（平台内部行为日聚合，D-488 计算；先建表）
CREATE TABLE IF NOT EXISTS `eb_meishida_market_heat` (
  `heat_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `market_cate_id` int unsigned NOT NULL,
  `stat_date` date NOT NULL,
  `sale_heat` int unsigned NOT NULL DEFAULT 0 COMMENT '售卖热度：在售商品数+上新',
  `purchase_heat` int unsigned NOT NULL DEFAULT 0 COMMENT '采购热度：浏览+RFQ+咨询',
  `trade_heat` int unsigned NOT NULL DEFAULT 0 COMMENT '交易热度：订单数/成交额',
  `sale_wow` decimal(8,2) NOT NULL DEFAULT 0,
  `purchase_wow` decimal(8,2) NOT NULL DEFAULT 0,
  `trade_wow` decimal(8,2) NOT NULL DEFAULT 0,
  `sale_yoy` decimal(8,2) NOT NULL DEFAULT 0,
  `purchase_yoy` decimal(8,2) NOT NULL DEFAULT 0,
  `trade_yoy` decimal(8,2) NOT NULL DEFAULT 0,
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`heat_id`),
  UNIQUE KEY `uk_cate_date` (`market_cate_id`, `stat_date`),
  KEY `idx_date` (`stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='行情热度日聚合（D-486/D-488）';

-- 5. 品类种子（一期 10 个，D-485 拍板）
INSERT INTO `eb_meishida_market_cate` (`cate_key`, `cate_name`, `store_cate_ids`, `unit_default`, `sort`) VALUES
('basa',       '巴沙鱼',   '14',   '元/斤', 10),
('shrimp',     '虾',       '16',   '元/斤', 20),
('squid',      '鱿鱼',     '21',   '元/斤', 30),
('whole_fish', '整鱼',     '15',   '元/斤', 40),
('fish_slice', '鱼片',     '20',   '元/斤', 50),
('fish_offal', '鱼杂类',   '19',   '元/斤', 60),
('crayfish',   '小龙虾',   '12,13','元/斤', 70),
('prepared',   '料理菜',   '31',   '元/件', 80),
('dimsum',     '中式包点', '32',   '元/件', 90),
('sausage',    '烤肠',     '25',   '元/件',100)
ON DUPLICATE KEY UPDATE
  `cate_name` = VALUES(`cate_name`),
  `store_cate_ids` = VALUES(`store_cate_ids`),
  `unit_default` = VALUES(`unit_default`),
  `sort` = VALUES(`sort`);

-- 6. 规格种子（常用规格，运营可在后台补充）
INSERT INTO `eb_meishida_market_spec` (`market_cate_id`, `spec_name`, `unit`, `sort`)
SELECT c.`market_cate_id`, s.`spec_name`, s.`unit`, s.`sort` FROM (
  SELECT 'basa' AS k, '0.7–1.0kg/尾' AS spec_name, '元/kg' AS unit, 1 AS sort UNION ALL
  SELECT 'basa', '2.5kg×4包（整件）', '元/件', 2 UNION ALL
  SELECT 'basa', '鱼柳 10kg/箱', '元/箱', 3 UNION ALL
  SELECT 'shrimp', '31-40只/斤', '元/斤', 1 UNION ALL
  SELECT 'shrimp', '41-50只/斤', '元/斤', 2 UNION ALL
  SELECT 'shrimp', '虾仁 2.5kg×4包', '元/件', 3 UNION ALL
  SELECT 'squid', '200-300g/条', '元/斤', 1 UNION ALL
  SELECT 'squid', '鱿鱼圈 2.5kg×4包', '元/件', 2 UNION ALL
  SELECT 'whole_fish', '1-1.5kg/条', '元/斤', 1 UNION ALL
  SELECT 'whole_fish', '2-3kg/条', '元/斤', 2 UNION ALL
  SELECT 'fish_slice', '2.5kg×4包', '元/件', 1 UNION ALL
  SELECT 'fish_slice', '5kg/箱', '元/箱', 2 UNION ALL
  SELECT 'fish_offal', '1kg/袋', '元/袋', 1 UNION ALL
  SELECT 'fish_offal', '5kg/箱', '元/箱', 2 UNION ALL
  SELECT 'crayfish', '4-6钱/只', '元/斤', 1 UNION ALL
  SELECT 'crayfish', '6-8钱/只', '元/斤', 2 UNION ALL
  SELECT 'crayfish', '清水虾 2.5kg×4包', '元/件', 3 UNION ALL
  SELECT 'prepared', '2.5kg×4包', '元/件', 1 UNION ALL
  SELECT 'prepared', '1kg/袋', '元/袋', 2 UNION ALL
  SELECT 'dimsum', '1kg/袋', '元/袋', 1 UNION ALL
  SELECT 'dimsum', '2.5kg×4包', '元/件', 2 UNION ALL
  SELECT 'sausage', '1kg/袋', '元/袋', 1 UNION ALL
  SELECT 'sausage', '5kg/箱', '元/箱', 2
) s JOIN `eb_meishida_market_cate` c ON c.`cate_key` = s.k
ON DUPLICATE KEY UPDATE
  `unit` = VALUES(`unit`),
  `sort` = VALUES(`sort`);
