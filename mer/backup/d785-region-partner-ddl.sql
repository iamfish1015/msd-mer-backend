-- D-785 区域合伙人（省/市）与区域工作台基础
-- 执行库：simadongpin_mer（prod）/ simadongpin_mer_test（test）
CREATE TABLE IF NOT EXISTS `eb_meishida_region_partner` (
  `partner_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '合伙人ID',
  `uid` int unsigned NOT NULL DEFAULT '0' COMMENT '用户uid',
  `level` varchar(16) NOT NULL DEFAULT 'city' COMMENT 'province省 / city市',
  `region_name` varchar(64) NOT NULL DEFAULT '' COMMENT '区域名称（省名/市名）',
  `city_names` varchar(512) NOT NULL DEFAULT '' COMMENT '省合伙人下辖城市，逗号分隔',
  `rate` decimal(6,4) NOT NULL DEFAULT '0.0000' COMMENT '服务费分成比例 0-1',
  `status` tinyint NOT NULL DEFAULT '1' COMMENT '1启用 0停用',
  `is_del` tinyint NOT NULL DEFAULT '0',
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`partner_id`),
  KEY `idx_uid` (`uid`),
  KEY `idx_region` (`level`,`region_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达区域合伙人';
