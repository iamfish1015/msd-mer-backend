#!/bin/bash
# D-389: 分类页三级结构修复（纯数据，回滚语句见下）
PW=$(grep '^PASSWORD' /opt/1panel/www/sites/test.mer.simadongpin.com/index/.env | sed 's/.*"\(.*\)"/\1/')
M() { docker exec crmeb-mer-mysql mysql --default-character-set=utf8mb4 -uroot -p"$PW" simadongpin_mer_test -e "$1" 2>&1 | grep -v 'Using a password'; }

echo '=== apply fix ==='
M "
-- 回滚:
-- DELETE FROM eb_store_category WHERE store_category_id=@top;
-- UPDATE eb_store_category SET pid=0, path='/', level=0 WHERE store_category_id BETWEEN 1 AND 8;
-- UPDATE eb_store_category SET path=CONCAT('/',pid,'/'), level=1 WHERE store_category_id BETWEEN 9 AND 37;
INSERT INTO eb_store_category (pid, cate_name, path, level, mer_id, is_show, is_hot, type, sort) VALUES (0,'驷马冻品','/',0,0,1,0,0,0);
SET @top := LAST_INSERT_ID();
SELECT @top AS top_id;
UPDATE eb_store_category SET pid=@top, path=CONCAT('/',@top,'/'), level=1, is_hot=1 WHERE store_category_id BETWEEN 1 AND 8 AND mer_id=0 AND pid=0;
UPDATE eb_store_category SET path=CONCAT('/',@top,'/',pid,'/'), level=2 WHERE store_category_id BETWEEN 9 AND 37 AND mer_id=0;
SELECT ROW_COUNT() AS l2_updated;
"

echo '=== wait 35s for category cache TTL(30s) ==='
sleep 35

BASE=https://test.mer.simadongpin.com
echo '=== verify category/lst tree ==='
curl -s "$BASE/api/store/product/category/lst" -o /tmp/d389-cate3.json -w 'http=%{http_code} size=%{size_download}\n'
python3 - <<'EOF'
import json
d = json.load(open('/tmp/d389-cate3.json'))
data = d.get('data') or {}
lst = data.get('list') or []
hot = data.get('hot') or []
def cnt(x):
    n = 0
    for c in x: n += 1 + cnt(c.get('children') or [])
    return n
print('top-level:', len(lst), 'total nodes:', cnt(lst), 'hot:', len(hot))
for t in lst:
    print(' top:', t['store_category_id'], t['cate_name'], '| children:', len(t.get('children') or []))
    for c in (t.get('children') or [])[:3]:
        print('   -', c['store_category_id'], c['cate_name'], '| grandchildren:', len(c.get('children') or []))
    print('   ...' if len(t.get('children') or [])>3 else '')
print('hot names:', [h['cate_name'] for h in hot])
EOF

echo '=== verify spu/lst pid=3 (水产海鲜) ==='
curl -s "$BASE/api/product/spu/lst?page=1&limit=5&pid=3" | python3 -c "import sys,json; d=json.load(sys.stdin); print('count:', (d.get('data') or {}).get('count'))"
echo '=== verify spu/lst pid=3 cate_pid=14 (巴沙鱼) ==='
curl -s "$BASE/api/product/spu/lst?page=1&limit=5&pid=3&cate_pid=14" | python3 -c "import sys,json; d=json.load(sys.stdin); print('count:', (d.get('data') or {}).get('count')); print([(x['product_id'],x['store_name']) for x in ((d.get('data') or {}).get('list') or [])[:5]])"
echo '=== regression: total 193 + new4 hidden ==='
curl -s "$BASE/api/product/spu/lst?page=1&limit=500" | python3 -c "
import sys,json
d=json.load(sys.stdin)
data=d.get('data') or {}
lst=data.get('list') or []
print('total:', data.get('count'))
bad=[x['store_name'] for x in lst if x['store_name'] in ('湄公大厨免浆巴沙肚250g×40包','联海鱿鱼足','蹦蹦鱼鲷鱼片150-200g','好余轩鱼腩(30袋)')]
print('new4 leaked:', bad if bad else 'NONE')
"
