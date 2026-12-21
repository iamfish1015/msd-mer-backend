#!/usr/bin/env python3
# D-387：成本迁入 + 四档价真锚重派生（服务器端）
import csv

def num(s):
    try: return float((s or '').strip().replace(' ',''))
    except: return None

rows = {}
with open('/tmp/zztx-v2.csv', encoding='gbk') as f:
    r = csv.reader(f)
    next(r)
    for row in r:
        if len(row) < 56: continue
        code = (row[1] or '').strip()
        if not code: continue
        rows[code] = dict(op=num(row[31]), retail=num(row[43]), cost=num(row[47]))

sku = {}   # code -> dict(pid, unique, price)
pid_order = []
for line in open('/tmp/sku-list.txt', encoding='utf-8'):
    p = line.rstrip('\n').split('|')
    if len(p) < 6: continue
    sku[p[2]] = dict(pid=int(p[0]), unique=p[1], price=float(p[3]))
    pid_order.append(int(p[0]))

LADDER = [(1,1.00),(10,0.95),(50,0.90)]
TYPES  = [('restaurant','retail',1.00),('chain','op',1.00),('canteen','op',0.98),('wholesale','op',0.96)]

lines = []
lines.append('-- D-387: cost 迁入 + 四档价真锚重派生（指掌天下更新版表）')
lines.append('-- 回滚: tier_price 从 eb_product_tier_price_bak_387 回填; cost 从 eb_store_product_bak_387_cost 回填')
lines.append('DROP TABLE IF EXISTS eb_product_tier_price_bak_387;')
lines.append('CREATE TABLE eb_product_tier_price_bak_387 AS SELECT * FROM eb_product_tier_price;')
lines.append('DROP TABLE IF EXISTS eb_store_product_bak_387_cost;')
lines.append('CREATE TABLE eb_store_product_bak_387_cost AS SELECT product_id, cost FROM eb_store_product;')
lines.append('DROP TABLE IF EXISTS _zztx_anchor_387;')
lines.append('CREATE TABLE _zztx_anchor_387 (bar_code VARCHAR(64) PRIMARY KEY, product_id INT, anchor_retail DECIMAL(10,2), anchor_op DECIMAL(10,2), cost DECIMAL(10,2));')

ins = []
for code, s in sku.items():
    t = rows.get(code)
    if t and t['retail'] is not None:
        retail = t['retail']
        op = 235.00 if code == 'XLX005' else t['op']
        cost = t['cost'] if t['cost'] is not None else 0
        ins.append(f"('{code}',{s['pid']},{retail:.2f},{op:.2f},{cost:.2f})")
lines.append('INSERT INTO _zztx_anchor_387 (bar_code, product_id, anchor_retail, anchor_op, cost) VALUES ' + ','.join(ins) + ';')

# cost 迁入（185 有源）
lines.append('UPDATE eb_store_product p JOIN _zztx_anchor_387 a ON a.product_id=p.product_id SET p.cost=a.cost;')
lines.append('UPDATE eb_store_product_attr_value v JOIN _zztx_anchor_387 a ON a.product_id=v.product_id SET v.cost=a.cost;')

# 四档价重派生：有源用表锚，无源保留旧锚(price)
lines.append('DELETE FROM eb_product_tier_price;')
lines.append("""INSERT INTO eb_product_tier_price (product_id, attr_unique, customer_type, min_qty, price, price_version)
SELECT s.pid, s.unique_code, t.ctype, t.mq,
       ROUND(CASE WHEN s.pid=88 AND t.ctype<>'restaurant' THEN 235.00
                  WHEN s.src='T' THEN (CASE t.ctype WHEN 'restaurant' THEN s.anchor_retail ELSE s.anchor_op END)
                  ELSE s.old_price END * t.rmul * t.disc, 2), 1
FROM (
  SELECT v.product_id pid, v.`unique` unique_code, v.product_id src_pid,
         COALESCE(a.bar_code,'') code,
         CASE WHEN a.bar_code IS NULL THEN 'N' ELSE 'T' END src,
         COALESCE(a.anchor_retail, p.price) anchor_retail,
         COALESCE(a.anchor_op, p.price) anchor_op,
         p.price old_price
  FROM eb_store_product_attr_value v
  JOIN eb_store_product p ON p.product_id=v.product_id AND p.is_show=1 AND p.is_del=0
  LEFT JOIN _zztx_anchor_387 a ON a.product_id=v.product_id
) s
JOIN (
  SELECT 'restaurant' ctype,1.00 rmul, 1 mq,1.00 disc UNION ALL
  SELECT 'restaurant',1.00,10,0.95 UNION ALL SELECT 'restaurant',1.00,50,0.90 UNION ALL
  SELECT 'chain',1.00,1,1.00 UNION ALL SELECT 'chain',1.00,10,0.95 UNION ALL SELECT 'chain',1.00,50,0.90 UNION ALL
  SELECT 'canteen',0.98,1,1.00 UNION ALL SELECT 'canteen',0.98,10,0.95 UNION ALL SELECT 'canteen',0.98,50,0.90 UNION ALL
  SELECT 'wholesale',0.96,1,1.00 UNION ALL SELECT 'wholesale',0.96,10,0.95 UNION ALL SELECT 'wholesale',0.96,50,0.90
) t ON 1=1;""")

lines.append('-- 断言')
lines.append('SELECT "total" chk, COUNT(*) v FROM eb_product_tier_price;')
lines.append('SELECT "cov" chk, SUM(c=12) full_cov, SUM(c<>12) broken FROM (SELECT product_id,COUNT(*) c FROM eb_product_tier_price GROUP BY product_id) x;')
lines.append('SELECT "p88" chk, customer_type, min_qty, price FROM eb_product_tier_price WHERE product_id=88 ORDER BY customer_type, min_qty;')
lines.append('SELECT "cost_nonzero" chk, COUNT(*) v FROM eb_store_product WHERE cost>0;')
lines.append('SELECT "tier_lt_cost" chk, COUNT(*) v FROM eb_product_tier_price t JOIN eb_store_product p ON p.product_id=t.product_id WHERE t.price<p.cost AND p.cost>0;')
lines.append('DROP TABLE _zztx_anchor_387;')

open('/tmp/d387.sql','w',encoding='utf-8').write('\n'.join(lines) + '\n')
print('SQL lines:', len(lines), '| anchor rows:', len(ins))
print('P88 XLX005 anchor: retail 260 op 235 cost 234 (XLX005 in anchor:', 'XLX005' in [i for i in sku if i in rows], ')')
print('src=T count:', sum(1 for c in sku if c in rows), '| src=N count:', sum(1 for c in sku if c not in rows))
