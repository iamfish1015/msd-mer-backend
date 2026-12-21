#!/bin/bash
# D-421/D-422 测试商品清理：用法 d421-cleanup.sh <product_id>
set -e
PID="${1:-0}"
if [ "$PID" = "0" ] || [ -z "$PID" ]; then
  echo no_pid
  exit 0
fi
cd /opt/1panel/www/sites/test.mer.simadongpin.com/index || exit 1
PW=$(grep -m1 '^PASSWORD' .env | sed 's/^[^=]*=//' | tr -d '"' | xargs)
q() { docker exec -i crmeb-mer-mysql mysql -uroot -p"$PW" --default-character-set=utf8mb4 --raw -N simadongpin_mer_test -e "$1"; }
for t in store_product_attr store_product_attr_value store_product_attr_result store_product_content store_product_cate store_product_sku parameter_value; do
  q "DELETE FROM eb_$t WHERE product_id=$PID" >/dev/null 2>&1
done
q "DELETE FROM eb_store_spu WHERE product_id=$PID AND product_type=0" >/dev/null 2>&1
q "DELETE FROM eb_product_tier_price WHERE product_id=$PID" >/dev/null 2>&1
q "DELETE FROM eb_meishida_product_ext WHERE product_id=$PID" >/dev/null 2>&1
q "DELETE FROM eb_store_cart WHERE product_id=$PID" >/dev/null 2>&1
q "DELETE FROM eb_store_product WHERE product_id=$PID" >/dev/null 2>&1
echo "cleaned=$PID"
echo "terminal_product=$(q "SELECT COUNT(*) FROM eb_store_product WHERE product_id=$PID")"
echo "terminal_tier=$(q "SELECT COUNT(*) FROM eb_product_tier_price WHERE product_id=$PID")"
echo "terminal_ext=$(q "SELECT COUNT(*) FROM eb_meishida_product_ext WHERE product_id=$PID")"
echo "terminal_spu=$(q "SELECT COUNT(*) FROM eb_store_spu WHERE product_id=$PID AND product_type=0")"
