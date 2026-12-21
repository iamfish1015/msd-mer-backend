-- D-417 冻品属性标准（C7）
-- 旁路表：不改 eb_store_product 核心表；一个商品一行
-- 回滚：DROP TABLE eb_meishida_product_ext
CREATE TABLE IF NOT EXISTS `eb_meishida_product_ext` (
  `product_id` int unsigned NOT NULL COMMENT '商品ID',
  `variety` varchar(64) NOT NULL DEFAULT '' COMMENT '品种',
  `brand_name` varchar(64) NOT NULL DEFAULT '' COMMENT '品牌',
  `standard_no` varchar(64) NOT NULL DEFAULT '' COMMENT '产品标准证号',
  `shelf_life` varchar(64) NOT NULL DEFAULT '' COMMENT '保质期',
  `storage_temp` varchar(64) NOT NULL DEFAULT '' COMMENT '储存温度',
  `exec_standard` varchar(64) NOT NULL DEFAULT '' COMMENT '执行标准',
  `glaze_rate` varchar(32) NOT NULL DEFAULT '' COMMENT '包冰率',
  `update_time` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`product_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = '每食达商品冻品属性（C7）';
