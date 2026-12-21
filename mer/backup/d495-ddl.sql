-- D-495 每食达菜品优先模型 v1（平台侧食材映射版）
-- 说明：D-198~D-204 的门店采样榜需 ≥100 家样本才外发；当前平台无门店采样数据，
--       本表先落平台菜品→主食材映射，用于菜品行情参考，不显示门店名、不冒充门店榜。
-- 回滚：DROP TABLE IF EXISTS eb_meishida_dish;

CREATE TABLE IF NOT EXISTS `eb_meishida_dish` (
  `dish_id` int unsigned NOT NULL AUTO_INCREMENT,
  `dish_key` varchar(32) NOT NULL COMMENT '稳定键',
  `dish_name` varchar(64) NOT NULL COMMENT '规范菜名',
  `main_cate_id` int unsigned NOT NULL COMMENT '主食材行情品类 id（eb_meishida_market_cate）',
  `ingredient_cate_ids` varchar(128) NOT NULL DEFAULT '' COMMENT '关联食材行情品类 id，逗号分隔',
  `usage_text` varchar(64) NOT NULL DEFAULT '' COMMENT '参考用量说明，如 10 人份约 2.5kg',
  `sample_stores` int unsigned NOT NULL DEFAULT 0 COMMENT '门店采样覆盖数（外部榜门槛用）',
  `publish_scope` varchar(16) NOT NULL DEFAULT 'model' COMMENT 'model=食材映射参考；sampled=门店采样榜',
  `sort` int NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1,
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`dish_id`),
  UNIQUE KEY `uk_dish_key` (`dish_key`),
  KEY `idx_main_cate` (`main_cate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='菜品优先模型 v1（D-495）';

INSERT INTO `eb_meishida_dish`
(`dish_key`, `dish_name`, `main_cate_id`, `ingredient_cate_ids`, `usage_text`, `sample_stores`, `publish_scope`, `sort`) VALUES
('sauerkraut_basa', '酸菜巴沙鱼', 1, '1', '10 人份约 2.5kg 巴沙鱼', 0, 'model', 10),
('boiled_shrimp', '白灼虾', 2, '2', '10 人份约 1.5kg 虾', 0, 'model', 20),
('sizzling_squid', '铁板鱿鱼', 3, '3', '10 人份约 2kg 鱿鱼', 0, 'model', 30),
('steamed_fish', '清蒸整鱼', 4, '4', '10 人份约 2kg 整鱼', 0, 'model', 40),
('boiled_fish_slice', '水煮鱼片', 5, '5', '10 人份约 2kg 鱼片', 0, 'model', 50),
('spicy_fish_offal', '香辣鱼杂', 6, '6,5', '10 人份约 1.5kg 鱼杂', 0, 'model', 60),
('spicy_crayfish', '麻辣小龙虾', 7, '7', '10 人份约 3kg 小龙虾', 0, 'model', 70),
('hotel_prepared', '酒店料理包', 8, '8', '10 人份约 4 包料理菜', 0, 'model', 80),
('cantonese_dimsum', '广式早茶点心', 9, '9', '10 人份约 3 袋中式包点', 0, 'model', 90),
('sausage_platter', '烤肠拼盘', 10, '10', '10 人份约 2kg 烤肠', 0, 'model', 100)
ON DUPLICATE KEY UPDATE
  `dish_name` = VALUES(`dish_name`),
  `main_cate_id` = VALUES(`main_cate_id`),
  `ingredient_cate_ids` = VALUES(`ingredient_cate_ids`),
  `usage_text` = VALUES(`usage_text`),
  `sort` = VALUES(`sort`);
