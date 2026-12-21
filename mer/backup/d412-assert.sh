#!/bin/bash
# D-412 后端断言执行器（无凭据；买家登录复用服务器已批准凭据源 /tmp/d396/d396-test.sh）
cd /opt/1panel/www/sites/test.mer.simadongpin.com/index || exit 1
BASE=https://test.mer.simadongpin.com
PW=$(grep -m1 '^PASSWORD' .env | sed 's/^[^=]*=//' | tr -d '"' | xargs)
DB=simadongpin_mer_test
q() { docker exec -i crmeb-mer-mysql mysql -uroot -p"$PW" --default-character-set=utf8mb4 --raw -N "$DB" -e "$1"; }
eval "$(sed -n '3,7p' /tmp/d396/d396-test.sh)"
echo "token_len=${#TA}"
rm -f /tmp/d412-*.json /tmp/d412-db-*.txt
ORDER_CREATED=0
GID=""
cleanup() {
  if [ "$ORDER_CREATED" = "1" ] && [ -n "$GID" ]; then
    q "UPDATE eb_store_product_attr_value SET stock = stock + 2 WHERE product_id = 2 AND \`unique\` = 'd412b0000001'" >/dev/null 2>&1
    q "UPDATE eb_store_product SET stock = stock + 2 WHERE product_id = 2" >/dev/null 2>&1
    q "UPDATE eb_store_order SET is_del = 1, msd_trade_stage = 0 WHERE group_order_id = $GID" >/dev/null 2>&1
    q "UPDATE eb_store_group_order SET is_del = 1, msd_trade_stage = 0 WHERE group_order_id = $GID" >/dev/null 2>&1
    ORDER_CREATED=0
  fi
  q "DELETE FROM eb_store_cart WHERE uid = 2 AND product_id = 2" >/dev/null 2>&1
}
trap cleanup EXIT

# DB 基线
q "SELECT spec_type,price,ot_price,stock FROM eb_store_product WHERE product_id=2" > /tmp/d412-db-product.txt
q "SELECT COUNT(*) FROM eb_store_product_attr WHERE product_id=2" > /tmp/d412-db-attr.txt
q "SELECT COUNT(*) FROM eb_store_product_attr_value WHERE product_id=2" > /tmp/d412-db-sku.txt
q "SELECT COUNT(*) FROM eb_product_tier_price WHERE product_id=2 AND attr_unique='d412b0000001'" > /tmp/d412-db-tier.txt
q "SELECT attr_values FROM eb_store_product_attr WHERE product_id=2" > /tmp/d412-db-attrvals.txt

# HTTP：详情 / SKU 接口 / 列表 / 单规格回归
curl -s "$BASE/api/store/product/detail/2" > /tmp/d412-guest-detail.json
curl -s -H "X-Token: $TA" "$BASE/api/store/product/detail/2" > /tmp/d412-auth-detail.json
curl -s -H "X-Token: $TA" "$BASE/api/store/product/get_attr_value/2" > /tmp/d412-attr.json
curl -s "$BASE/api/store/product/get_attr_value/2" > /tmp/d412-attr-guest.json
curl -s -H "X-Token: $TA" "$BASE/api/store/product/get_spec/2" > /tmp/d412-spec.json
curl -s -H "X-Token: $TA" "$BASE/api/product/spu/lst?page=1&limit=100&keyword=%E5%B7%B4%E6%B2%99%E9%B1%BC%E6%9F%B3" > /tmp/d412-list.json
curl -s -H "X-Token: $TA" "$BASE/api/store/product/detail/88" > /tmp/d412-detail88.json

# 购物车：半件 ×2 + 整件 ×1
q "DELETE FROM eb_store_cart WHERE uid=2 AND product_id=2" >/dev/null 2>&1
curl -s -X POST -H "X-Token: $TA" -H "Content-Type: application/json" -d '{"product_id":2,"product_attr_unique":"d412b0000001","cart_num":2,"product_type":0,"is_new":0}' "$BASE/api/user/cart/create" > /tmp/d412-cart-create-b.json
curl -s -X POST -H "X-Token: $TA" -H "Content-Type: application/json" -d '{"product_id":2,"product_attr_unique":"2f636f067f80","cart_num":1,"product_type":0,"is_new":0}' "$BASE/api/user/cart/create" > /tmp/d412-cart-create-a.json
curl -s -H "X-Token: $TA" "$BASE/api/user/cart/lst" > /tmp/d412-cart.json

CID_B=$(python3 - <<'PY'
import json
try:
    data = json.load(open('/tmp/d412-cart.json'))
except Exception:
    data = {}
for group in (data.get('data') or {}).get('list') or []:
    for item in group.get('list') or []:
        if (item.get('productAttr') or {}).get('unique') == 'd412b0000001':
            print(item.get('cart_id') or 0)
            raise SystemExit
print(0)
PY
)
echo "cid_b=$CID_B"
ADDR=$(curl -s -H "X-Token: $TA" "$BASE/api/user/address/lst" | python3 -c "import sys,json;d=json.load(sys.stdin);l=(d.get('data') or {}).get('list') or [];print(l[0].get('address_id',0) if l else 0)")
echo "addr=$ADDR"
curl -s -X POST -H "X-Token: $TA" -H "Content-Type: application/json" -d "{\"cart_id\":[$CID_B],\"address_id\":$ADDR}" "$BASE/api/v2/order/check" > /tmp/d412-checkorder.json
KEY=$(python3 -c "import json;d=json.load(open('/tmp/d412-checkorder.json'));print((d.get('data') or {}).get('key',''))")
echo "key_len=${#KEY}"
curl -s -X POST -H "X-Token: $TA" -H "Content-Type: application/json" -d "{\"cart_id\":[$CID_B],\"address_id\":$ADDR,\"key\":\"$KEY\",\"pay_type\":\"weixin\",\"mark\":{}}" "$BASE/api/v2/order/create" > /tmp/d412-createorder.json
GID=$(python3 -c "import json;d=json.load(open('/tmp/d412-createorder.json'));print((d.get('data') or {}).get('order_id',0))")
echo "gid=$GID"
if [ "$GID" != "0" ] && [ -n "$GID" ]; then
  ORDER_CREATED=1
  q "SELECT product_sku, JSON_UNQUOTE(JSON_EXTRACT(cart_info,'\$.productAttr.sku')) FROM eb_store_order_product WHERE product_id=2 ORDER BY order_product_id DESC LIMIT 1" > /tmp/d412-db-orderproduct.txt
  q "SELECT pay_price, total_postage, msd_trade_stage FROM eb_store_order WHERE group_order_id=$GID ORDER BY order_id ASC LIMIT 1" > /tmp/d412-db-order.txt
  q "SELECT stock FROM eb_store_product_attr_value WHERE product_id=2 AND \`unique\`='d412b0000001'" > /tmp/d412-db-sku-stock.txt
  q "SELECT stock FROM eb_store_product WHERE product_id=2" > /tmp/d412-db-product-stock.txt
fi

# 清理测试订单与购物车，复核库存回滚
cleanup
q "SELECT stock FROM eb_store_product_attr_value WHERE product_id=2 AND \`unique\`='d412b0000001'" > /tmp/d412-db-sku-stock-after.txt
q "SELECT stock FROM eb_store_product WHERE product_id=2" > /tmp/d412-db-product-stock-after.txt

python3 /tmp/d412/d412-assert.py
RC=$?
echo "assert_rc=$RC"
exit $RC
