#!/bin/bash
cd /opt/1panel/www/sites/test.mer.simadongpin.com/index || exit 1
PW=$(grep -m1 '^PASSWORD' .env | sed 's/^[^=]*=//' | tr -d '"' | xargs)
q() { docker exec -i crmeb-mer-mysql mysql -uroot -p"$PW" --default-character-set=utf8mb4 --raw -N simadongpin_mer_test -e "$1"; }
rm -f /tmp/d421-pid.txt
eval "$(sed -n '3,7p' /tmp/d396/d396-test.sh)"
export TOKEN="$TA"
BEFORE=$(q "SELECT COUNT(*) FROM eb_store_product WHERE mer_id=2 AND is_del=0")
echo "before=$BEFORE token_len=${#TOKEN}"
python3 /tmp/d421/d421-assert.py
RC=$?
PID=$(cat /tmp/d421-pid.txt 2>/dev/null || true)
if [ -n "$PID" ] && [ "$PID" != "0" ]; then
  for t in store_product_attr store_product_attr_value store_product_attr_result store_product_content store_product_cate store_product_sku parameter_value; do
    q "DELETE FROM eb_$t WHERE product_id=$PID" >/dev/null 2>&1
  done
  q "DELETE FROM eb_store_spu WHERE product_id=$PID AND product_type=0" >/dev/null 2>&1
  q "DELETE FROM eb_product_tier_price WHERE product_id=$PID" >/dev/null 2>&1
  q "DELETE FROM eb_meishida_product_ext WHERE product_id=$PID" >/dev/null 2>&1
  q "DELETE FROM eb_store_cart WHERE product_id=$PID" >/dev/null 2>&1
  q "DELETE FROM eb_store_product WHERE product_id=$PID" >/dev/null 2>&1
fi
AFTER=$(q "SELECT COUNT(*) FROM eb_store_product WHERE mer_id=2 AND is_del=0")
echo "after=$AFTER"
if [ -n "$PID" ]; then
  echo "terminal_product=$(q "SELECT COUNT(*) FROM eb_store_product WHERE product_id=$PID")"
  echo "terminal_tier=$(q "SELECT COUNT(*) FROM eb_product_tier_price WHERE product_id=$PID")"
  echo "terminal_ext=$(q "SELECT COUNT(*) FROM eb_meishida_product_ext WHERE product_id=$PID")"
  echo "terminal_cart=$(q "SELECT COUNT(*) FROM eb_store_cart WHERE product_id=$PID")"
  echo "terminal_spu=$(q "SELECT COUNT(*) FROM eb_store_spu WHERE product_id=$PID AND product_type=0")"
fi
echo "assert_rc=$RC"
exit $RC
