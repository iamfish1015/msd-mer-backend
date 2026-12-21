-- D-522 G7 开屏/弹窗 + 专题配置（test 库）
-- 幂等：CREATE TABLE IF NOT EXISTS；回滚见文件末尾 DROP。

CREATE TABLE IF NOT EXISTS `eb_meishida_promo_popup` (
  `promo_id` int unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(16) NOT NULL DEFAULT 'popup' COMMENT 'splash 开屏 / popup 弹窗',
  `title` varchar(64) NOT NULL DEFAULT '',
  `image` varchar(255) NOT NULL DEFAULT '' COMMENT '图片 URL',
  `link_type` varchar(16) NOT NULL DEFAULT 'none' COMMENT 'none/page/topic/product/coupon',
  `link_value` varchar(255) NOT NULL DEFAULT '' COMMENT '链接参数',
  `audience` varchar(16) NOT NULL DEFAULT 'all' COMMENT 'all/new/level/member',
  `min_level` tinyint NOT NULL DEFAULT 0 COMMENT 'audience=level 时最低等级',
  `start_time` datetime DEFAULT NULL,
  `end_time` datetime DEFAULT NULL,
  `frequency` varchar(16) NOT NULL DEFAULT 'once_day' COMMENT 'once_day/once_launch',
  `priority` int NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`promo_id`),
  KEY `idx_type_status` (`type`, `status`),
  KEY `idx_time` (`start_time`, `end_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达开屏/弹窗配置（G7）';

CREATE TABLE IF NOT EXISTS `eb_meishida_promo_topic` (
  `topic_id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(64) NOT NULL DEFAULT '',
  `subtitle` varchar(128) NOT NULL DEFAULT '',
  `theme` varchar(16) NOT NULL DEFAULT 'stock' COMMENT 'stock/school/spring',
  `banner` varchar(255) NOT NULL DEFAULT '' COMMENT '横幅图 URL',
  `product_ids` varchar(255) NOT NULL DEFAULT '' COMMENT '商品 ID，逗号分隔，最多 20 个',
  `sort` int NOT NULL DEFAULT 0,
  `start_time` datetime DEFAULT NULL,
  `end_time` datetime DEFAULT NULL,
  `status` tinyint NOT NULL DEFAULT 1,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`topic_id`),
  KEY `idx_status_sort` (`status`, `sort`),
  KEY `idx_time` (`start_time`, `end_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达专题配置（G7）';

-- 回滚（确认无数据或已备份后执行）：
-- DROP TABLE IF EXISTS `eb_meishida_promo_topic`;
-- DROP TABLE IF EXISTS `eb_meishida_promo_popup`;
