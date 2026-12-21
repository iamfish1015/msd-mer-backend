-- =====================================================================
-- D-385：193 商品四档价真数据切片（test 站）
-- 口径：D-056 锚点 + D-040 阶梯（10件×0.95 / 50件×0.90，上限15%）
--   restaurant = 零售价（eb_store_product.price）
--   chain      = 默认订货价（test 库无独立订货价字段，锚点=price；
--                XLX005 特例按 D-057 人工核价 235 派生）
--   canteen    = 订货价 × 0.98
--   wholesale  = 订货价 × 0.96
-- XLX010：未迁入 test 库（193 可导入 / 1 暂不上架，D-057），天然排除
-- 回滚：
--   DELETE FROM eb_product_tier_price;
--   INSERT INTO eb_product_tier_price SELECT * FROM eb_product_tier_price_bak_385;
-- =====================================================================

DROP TABLE IF EXISTS eb_product_tier_price_bak_385;
CREATE TABLE eb_product_tier_price_bak_385 AS SELECT * FROM eb_product_tier_price;

DELETE FROM eb_product_tier_price;

INSERT INTO eb_product_tier_price (product_id, attr_unique, customer_type, min_qty, price, price_version)
SELECT v.product_id, v.`unique`, t.ctype, t.mq,
       ROUND((CASE WHEN v.product_id = 88 AND t.ctype <> 'restaurant' THEN 235.00
                   ELSE p.price END) * t.rmul * t.disc, 2) AS price, 1
FROM eb_store_product_attr_value v
JOIN eb_store_product p
  ON p.product_id = v.product_id AND p.is_show = 1 AND p.is_del = 0
JOIN (
  SELECT 'restaurant' ctype, 1.00 rmul,  1 mq, 1.00 disc UNION ALL
  SELECT 'restaurant', 1.00, 10, 0.95 UNION ALL
  SELECT 'restaurant', 1.00, 50, 0.90 UNION ALL
  SELECT 'chain', 1.00,  1, 1.00 UNION ALL
  SELECT 'chain', 1.00, 10, 0.95 UNION ALL
  SELECT 'chain', 1.00, 50, 0.90 UNION ALL
  SELECT 'canteen', 0.98,  1, 1.00 UNION ALL
  SELECT 'canteen', 0.98, 10, 0.95 UNION ALL
  SELECT 'canteen', 0.98, 50, 0.90 UNION ALL
  SELECT 'wholesale', 0.96,  1, 1.00 UNION ALL
  SELECT 'wholesale', 0.96, 10, 0.95 UNION ALL
  SELECT 'wholesale', 0.96, 50, 0.90
) t ON 1=1;

-- ---------------- 验证 ----------------
-- 期望 2316 = 193 × 4 × 3
SELECT COUNT(*) total, COUNT(DISTINCT product_id) products, COUNT(DISTINCT customer_type) types FROM eb_product_tier_price;
-- 每商品 12 行全覆盖
SELECT SUM(c=12) full_cov, SUM(c<>12) broken FROM (SELECT product_id,COUNT(*) c FROM eb_product_tier_price GROUP BY product_id) x;
-- XLX005（product 88）特例核对：restaurant 锚 260，其余锚 235
SELECT customer_type, min_qty, price FROM eb_product_tier_price WHERE product_id=88 ORDER BY customer_type, min_qty;
-- 商品 1 对照种子：restaurant 178/169.10/160.20，canteen 174.44，wholesale 170.88
SELECT customer_type, min_qty, price FROM eb_product_tier_price WHERE product_id=1 ORDER BY customer_type, min_qty;
-- 无 0 价 / 负价 / 超 9 位
SELECT COUNT(*) bad FROM eb_product_tier_price WHERE price<=0;
