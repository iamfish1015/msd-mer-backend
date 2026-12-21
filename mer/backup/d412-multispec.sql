-- D-412 多规格演示数据：商品 2（桂海岛八成去皮巴沙鱼柳 2.5kg*4包）
-- 依据：D-412 / D-038 / D-040 / D-070
-- 回滚：backend/backup/d412-rollback.sql
-- 前提：商品 2 改造前无订单、无购物车引用（2026-11-22 实测）
-- 执行：docker exec -i crmeb-mer-mysql mysql -uroot -p*** --default-character-set=utf8mb4 simadongpin_mer_test < d412-multispec.sql

-- 0) 一次性备份（重复执行不会覆盖首次备份）
CREATE TABLE IF NOT EXISTS eb_d412_bak_product AS SELECT * FROM eb_store_product WHERE product_id = 2;
CREATE TABLE IF NOT EXISTS eb_d412_bak_attr_value AS SELECT * FROM eb_store_product_attr_value WHERE product_id = 2;
CREATE TABLE IF NOT EXISTS eb_d412_bak_attr_result AS SELECT * FROM eb_store_product_attr_result WHERE product_id = 2;
CREATE TABLE IF NOT EXISTS eb_d412_bak_tier AS SELECT * FROM eb_product_tier_price WHERE product_id = 2;
CREATE TABLE IF NOT EXISTS eb_d412_bak_spu AS SELECT * FROM eb_store_spu WHERE product_id = 2 AND product_type = 0;

START TRANSACTION;

-- 1) 规格组：包装（整件 / 半件）
DELETE FROM eb_store_product_attr WHERE product_id = 2;
INSERT INTO eb_store_product_attr (product_id, attr_name, attr_values, type)
VALUES (2, '包装', '2.5kg×4包（整件）-!-2.5kg×2包（半件）', 0);

-- 2) 整件 SKU：沿用原 unique 2f636f067f80，设为默认选中
UPDATE eb_store_product_attr_value
SET detail = '["2.5kg×4包（整件）"]',
    sku = '2.5kg×4包（整件）',
    price = 165.00,
    ot_price = 165.00,
    stock = 100,
    is_show = 1,
    is_default_select = 1
WHERE product_id = 2 AND `unique` = '2f636f067f80';

-- 3) 半件 SKU：新增 unique d412b0000001
DELETE FROM eb_store_product_attr_value WHERE product_id = 2 AND `unique` = 'd412b0000001';
INSERT INTO eb_store_product_attr_value
(product_id, detail, sku, stock, sales, image, bar_code, cost, ot_price, price, volume, weight, type, extension_one, extension_two, `unique`, svip_price, library_id, bar_code_number, is_default_select, is_show, settlement_price)
SELECT product_id, '["2.5kg×2包（半件）"]', '2.5kg×2包（半件）', 50, 0, image, 'SC0081-B', 0.00, 92.00, 92.00, 0.00, 0.00, 0, 0.00, 0.00, 'd412b0000001', 0.00, 0, '', 0, 1, 0.00
FROM eb_store_product_attr_value
WHERE product_id = 2 AND `unique` = '2f636f067f80'
LIMIT 1;

-- 4) 半件 SKU 档位价（整件原 12 条保持不变；价格为半件口径）
DELETE FROM eb_product_tier_price WHERE product_id = 2 AND attr_unique = 'd412b0000001';
INSERT INTO eb_product_tier_price (product_id, attr_unique, customer_type, min_qty, price, price_version, status) VALUES
(2, 'd412b0000001', 'canteen', 1, 90.00, 1, 1),
(2, 'd412b0000001', 'canteen', 10, 85.50, 1, 1),
(2, 'd412b0000001', 'canteen', 50, 81.00, 1, 1),
(2, 'd412b0000001', 'chain', 1, 92.00, 1, 1),
(2, 'd412b0000001', 'chain', 10, 87.50, 1, 1),
(2, 'd412b0000001', 'chain', 50, 83.00, 1, 1),
(2, 'd412b0000001', 'restaurant', 1, 92.00, 1, 1),
(2, 'd412b0000001', 'restaurant', 10, 87.50, 1, 1),
(2, 'd412b0000001', 'restaurant', 50, 83.00, 1, 1),
(2, 'd412b0000001', 'wholesale', 1, 88.50, 1, 1),
(2, 'd412b0000001', 'wholesale', 10, 84.00, 1, 1),
(2, 'd412b0000001', 'wholesale', 50, 79.50, 1, 1);

-- 5) 商品主表：多规格开关、起价、总库存；SPU 同步起价
UPDATE eb_store_product
SET spec_type = 1, price = 92.00, ot_price = 92.00, stock = 150
WHERE product_id = 2;

UPDATE eb_store_spu
SET price = 92.00, ot_price = 92.00
WHERE product_id = 2 AND product_type = 0;

-- 6) 后台编辑回显结构
UPDATE eb_store_product_attr_result
SET result = '{"attr":[{"attr_name":"包装","attr_values":["2.5kg×4包（整件）","2.5kg×2包（半件）"]}],"attrValue":[{"detail":["2.5kg×4包（整件）"],"price":165,"ot_price":165,"cost":0,"stock":100,"sales":0,"image":"/uploads/meishida/305.jpg","bar_code":"SC0081","weight":0,"volume":0,"svip_price":0,"extension_one":0,"extension_two":0},{"detail":["2.5kg×2包（半件）"],"price":92,"ot_price":92,"cost":0,"stock":50,"sales":0,"image":"/uploads/meishida/305.jpg","bar_code":"SC0081-B","weight":0,"volume":0,"svip_price":0,"extension_one":0,"extension_two":0}],"params":[]}',
    change_time = UNIX_TIMESTAMP()
WHERE product_id = 2;

COMMIT;
