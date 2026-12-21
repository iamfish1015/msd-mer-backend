-- =====================================================================
-- 每食达 价格链切片迁移（X-006 档位价 + D-048 快照）
-- 依据：D-038 定价主链 / D-034 四类客户 / D-040 阶梯量价 / D-070 cost 兜底
-- 目标库：test.mer.simadongpin.com（test 站）；生产站禁执行
-- 回滚：
--   DROP TABLE IF EXISTS eb_product_tier_price;
--   ALTER TABLE eb_user DROP COLUMN customer_type;
-- =====================================================================

CREATE TABLE IF NOT EXISTS eb_product_tier_price (
  tier_price_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '商品ID',
  attr_unique VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'SKU unique，空=商品级规则',
  customer_type VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'wholesale二批/chain餐饮连锁/restaurant餐饮门店/canteen政企校食堂（D-034）',
  min_qty INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '阶梯起购件数（D-040 整档计价）',
  price DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT '该档销售价',
  price_version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '价目表版本（D-048 快照要素）',
  status TINYINT NOT NULL DEFAULT 1 COMMENT '1有效 0停用',
  create_time DATETIME DEFAULT CURRENT_TIMESTAMP COMMENT '取价时间基准之一',
  update_time DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sku_type (product_id, attr_unique, customer_type, min_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='SKU×客户类型档位价';

ALTER TABLE eb_user
  ADD COLUMN customer_type VARCHAR(20) NOT NULL DEFAULT '' COMMENT '客户类型（D-034）：wholesale/chain/restaurant/canteen，空=未认证' AFTER is_svip;

-- ---------------------------------------------------------------------
-- 种子数据：test 站现有 SKU（2026-11-21 实测）
--   P1 uid 商品 1（unique=23820dcc5090，原价 178.00）
--   P2 商品 2（unique=2f636f067f80，原价 165.00）
--   P3 商品 3（unique=e2fe28308fd0，原价 165.00）
-- 锚点口径（D-056 思路，test 演示数据单基准价 P 派生）：
--   restaurant=P / chain=P / canteen=P*0.98 / wholesale=P*0.96（1 件档）
--   阶梯折扣（D-040 上限 15%）：10 件=P*0.94~0.95，50 件=P*0.86~0.90
-- ---------------------------------------------------------------------
INSERT INTO eb_product_tier_price (product_id, attr_unique, customer_type, min_qty, price, price_version)
SELECT t.pid, t.sku, t.ctype, t.mq, ROUND(t.price, 2), 1
FROM (
  -- 商品 1，基准 178
  SELECT 1 AS pid,'23820dcc5090' AS sku,'restaurant' AS ctype, 1 AS mq, 178.00 AS price UNION ALL
  SELECT 1,'23820dcc5090','restaurant',10,169.10 UNION ALL
  SELECT 1,'23820dcc5090','restaurant',50,160.20 UNION ALL
  SELECT 1,'23820dcc5090','chain', 1,178.00 UNION ALL
  SELECT 1,'23820dcc5090','chain',10,167.32 UNION ALL
  SELECT 1,'23820dcc5090','chain',50,158.42 UNION ALL
  SELECT 1,'23820dcc5090','canteen', 1,174.44 UNION ALL
  SELECT 1,'23820dcc5090','canteen',10,165.44 UNION ALL
  SELECT 1,'23820dcc5090','canteen',50,157.04 UNION ALL
  SELECT 1,'23820dcc5090','wholesale', 1,170.88 UNION ALL
  SELECT 1,'23820dcc5090','wholesale',10,162.28 UNION ALL
  SELECT 1,'23820dcc5090','wholesale',50,153.08 UNION ALL
  -- 商品 2，基准 165
  SELECT 2,'2f636f067f80','restaurant', 1,165.00 UNION ALL
  SELECT 2,'2f636f067f80','restaurant',10,156.75 UNION ALL
  SELECT 2,'2f636f067f80','restaurant',50,148.50 UNION ALL
  SELECT 2,'2f636f067f80','chain', 1,165.00 UNION ALL
  SELECT 2,'2f636f067f80','chain',10,155.10 UNION ALL
  SELECT 2,'2f636f067f80','chain',50,146.85 UNION ALL
  SELECT 2,'2f636f067f80','canteen', 1,161.70 UNION ALL
  SELECT 2,'2f636f067f80','canteen',10,153.45 UNION ALL
  SELECT 2,'2f636f067f80','canteen',50,145.20 UNION ALL
  SELECT 2,'2f636f067f80','wholesale', 1,158.40 UNION ALL
  SELECT 2,'2f636f067f80','wholesale',10,150.15 UNION ALL
  SELECT 2,'2f636f067f80','wholesale',50,141.90 UNION ALL
  -- 商品 3，基准 165
  SELECT 3,'e2fe28308fd0','restaurant', 1,165.00 UNION ALL
  SELECT 3,'e2fe28308fd0','restaurant',10,156.75 UNION ALL
  SELECT 3,'e2fe28308fd0','restaurant',50,148.50 UNION ALL
  SELECT 3,'e2fe28308fd0','chain', 1,165.00 UNION ALL
  SELECT 3,'e2fe28308fd0','chain',10,155.10 UNION ALL
  SELECT 3,'e2fe28308fd0','chain',50,146.85 UNION ALL
  SELECT 3,'e2fe28308fd0','canteen', 1,161.70 UNION ALL
  SELECT 3,'e2fe28308fd0','canteen',10,153.45 UNION ALL
  SELECT 3,'e2fe28308fd0','canteen',50,145.20 UNION ALL
  SELECT 3,'e2fe28308fd0','wholesale', 1,158.40 UNION ALL
  SELECT 3,'e2fe28308fd0','wholesale',10,150.15 UNION ALL
  SELECT 3,'e2fe28308fd0','wholesale',50,141.90
) t;

-- 测试账号档位（D-034 认证模拟；fuyan001 复验后删除）：
UPDATE eb_user SET customer_type = 'restaurant' WHERE account = 'fuyan001';
