-- D-412 回滚：商品 2 恢复单规格
-- 依据备份表：eb_d412_bak_product / eb_d412_bak_attr_value / eb_d412_bak_attr_result / eb_d412_bak_tier
-- 执行：docker exec -i crmeb-mer-mysql mysql -uroot -p*** --default-character-set=utf8mb4 simadongpin_mer_test < d412-rollback.sql

START TRANSACTION;

-- 1) 规格组：原始为空
DELETE FROM eb_store_product_attr WHERE product_id = 2;

-- 2) 删除新增的半件 SKU，恢复整件 SKU 原值
DELETE FROM eb_store_product_attr_value
WHERE product_id = 2
  AND `unique` NOT IN (SELECT `unique` FROM eb_d412_bak_attr_value WHERE product_id = 2);

UPDATE eb_store_product_attr_value v
JOIN eb_d412_bak_attr_value b ON b.value_id = v.value_id
SET v.sku = b.sku,
    v.detail = b.detail,
    v.price = b.price,
    v.ot_price = b.ot_price,
    v.stock = b.stock,
    v.is_default_select = b.is_default_select,
    v.is_show = b.is_show
WHERE v.product_id = 2;

-- 3) 删除半件档位价（整件原档位未改动）
DELETE FROM eb_product_tier_price WHERE product_id = 2 AND attr_unique = 'd412b0000001';

-- 4) 商品主表与 SPU 恢复
UPDATE eb_store_product p
JOIN eb_d412_bak_product b ON b.product_id = p.product_id
SET p.spec_type = b.spec_type,
    p.price = b.price,
    p.ot_price = b.ot_price,
    p.stock = b.stock
WHERE p.product_id = 2;

UPDATE eb_store_spu s
JOIN eb_d412_bak_spu b ON b.spu_id = s.spu_id
SET s.price = b.price,
    s.ot_price = b.ot_price
WHERE s.product_id = 2 AND s.product_type = 0;

-- 5) 后台编辑回显结构恢复
UPDATE eb_store_product_attr_result r
JOIN eb_d412_bak_attr_result b ON b.product_id = r.product_id
SET r.result = b.result,
    r.change_time = b.change_time
WHERE r.product_id = 2;

COMMIT;
