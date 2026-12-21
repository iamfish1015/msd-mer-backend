-- D-417 演示数据：商品 2（桂海岛八成去皮巴沙鱼柳）
-- 说明：品种/品牌来自商品名；保质期/储存温度为演示值，实际以包装标签为准；
--       产品标准证号/执行标准/包冰率先留空，待运营按包装标签补录（不编造证号）。
-- 回滚：DELETE FROM eb_meishida_product_ext WHERE product_id = 2;
INSERT INTO `eb_meishida_product_ext`
(`product_id`, `variety`, `brand_name`, `standard_no`, `shelf_life`, `storage_temp`, `exec_standard`, `glaze_rate`)
VALUES
(2, '巴沙鱼', '桂海岛', '', '12个月', '-18℃以下', '', '')
ON DUPLICATE KEY UPDATE
  `variety` = VALUES(`variety`),
  `brand_name` = VALUES(`brand_name`),
  `standard_no` = VALUES(`standard_no`),
  `shelf_life` = VALUES(`shelf_life`),
  `storage_temp` = VALUES(`storage_temp`),
  `exec_standard` = VALUES(`exec_standard`),
  `glaze_rate` = VALUES(`glaze_rate`);
