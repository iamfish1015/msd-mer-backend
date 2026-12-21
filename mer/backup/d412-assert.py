#!/usr/bin/env python3
# D-412 后端断言：多规格 SKU + per-SKU 档位价 + 成本价红线
# 输入文件由 d412-assert.sh 生成；无凭据。
import json
import sys

FAILS = []


def load(path):
    try:
        with open(path, encoding='utf-8') as f:
            return json.load(f)
    except Exception as exc:
        return {'_load_error': str(exc)}


def walk(obj):
    if isinstance(obj, dict):
        yield obj
        for value in obj.values():
            yield from walk(value)
    elif isinstance(obj, list):
        for value in obj:
            yield from walk(value)


def find_keys(obj, name):
    out = []
    if isinstance(obj, dict):
        for key, value in obj.items():
            if key == name:
                out.append(value)
            out += find_keys(value, name)
    elif isinstance(obj, list):
        for value in obj:
            out += find_keys(value, name)
    return out


def num(value):
    try:
        return float(value or 0)
    except Exception:
        return 0.0


def ladder(items):
    return [(int(item.get('min_qty') or 0), num(item.get('price'))) for item in (items or [])]


def sku_values(sku):
    return list(sku.values()) if isinstance(sku, dict) else list(sku or [])


def check(name, cond, detail=''):
    if cond:
        print('PASS', name)
    else:
        print('FAIL', name, repr(detail)[:300])
        FAILS.append(name)


def read_text(path):
    with open(path, encoding='utf-8') as f:
        return f.read().strip()


# ---------- DB 终态 ----------
product_row = read_text('/tmp/d412-db-product.txt').split('\t')
check('db.product.spec_type', product_row[0] == '1', product_row)
check('db.product.price', num(product_row[1]) == 92.0, product_row)
check('db.product.stock', product_row[3] == '150', product_row)
check('db.attr.count', read_text('/tmp/d412-db-attr.txt') == '1')
check('db.sku.count', read_text('/tmp/d412-db-sku.txt') == '2')
check('db.tier_b.count', read_text('/tmp/d412-db-tier.txt') == '12')
attr_values = read_text('/tmp/d412-db-attrvals.txt')
check('db.attr.values', '整件' in attr_values and '半件' in attr_values, attr_values)

# ---------- 游客详情 ----------
guest = load('/tmp/d412-guest-detail.json').get('data') or {}
check('guest.spec_type', str(guest.get('spec_type')) == '1', guest.get('spec_type'))
check('guest.attr.groups', len(guest.get('attr') or []) == 1, guest.get('attr'))
check('guest.sku.count', len(guest.get('sku') or {}) == 2, list((guest.get('sku') or {}).keys()))
check('guest.price_zero', num(guest.get('price')) == 0.0, guest.get('price'))
check('guest.no_cost', len(find_keys(guest, 'cost')) == 0)

# ---------- 登录详情（restaurant） ----------
auth = load('/tmp/d412-auth-detail.json').get('data') or {}
skus = sku_values(auth.get('sku'))
sku_a = next((item for item in skus if item.get('unique') == '2f636f067f80'), {})
sku_b = next((item for item in skus if item.get('unique') == 'd412b0000001'), {})
check('auth.spec_type', str(auth.get('spec_type')) == '1', auth.get('spec_type'))
check('auth.price.default', num(auth.get('price')) == 165.0, auth.get('price'))
check('auth.price_visible', str(auth.get('price_visible')) == '1', auth.get('price_visible'))
check('auth.sku.count', len(skus) == 2, len(skus))
check('auth.a.price', num(sku_a.get('price')) == 165.0, sku_a.get('price'))
check('auth.b.price', num(sku_b.get('price')) == 92.0, sku_b.get('price'))
check('auth.a.ladder', ladder(sku_a.get('tier_ladder')) == [(1, 165.0), (10, 156.75), (50, 148.5)], sku_a.get('tier_ladder'))
check('auth.b.ladder', ladder(sku_b.get('tier_ladder')) == [(1, 92.0), (10, 87.5), (50, 83.0)], sku_b.get('tier_ladder'))
check('auth.top_ladder.default_a', ladder(auth.get('tier_ladder')) == [(1, 165.0), (10, 156.75), (50, 148.5)], auth.get('tier_ladder'))
check('auth.no_cost', len(find_keys(auth, 'cost')) == 0)

# ---------- get_attr_value ----------
attr_resp = load('/tmp/d412-attr.json')
check('attr.status', attr_resp.get('status') == 200, attr_resp)
attr_data = attr_resp.get('data') or {}
attr_list = attr_data.get('attrValue') or []
attr_a = next((item for item in attr_list if item.get('unique') == '2f636f067f80'), {})
attr_b = next((item for item in attr_list if item.get('unique') == 'd412b0000001'), {})
check('attr.no_cost', len(find_keys(attr_data, 'cost')) == 0)
check('attr.a.price', num(attr_a.get('price')) == 165.0, attr_a.get('price'))
check('attr.b.price', num(attr_b.get('price')) == 92.0, attr_b.get('price'))
check('attr.b.visible', str(attr_b.get('price_visible')) == '1', attr_b.get('price_visible'))
check('attr.b.ladder', ladder(attr_b.get('tier_ladder')) == [(1, 92.0), (10, 87.5), (50, 83.0)], attr_b.get('tier_ladder'))
check('attr.guest.status', load('/tmp/d412-attr-guest.json').get('status') == 400)

# ---------- get_spec ----------
spec_resp = load('/tmp/d412-spec.json')
if spec_resp.get('status') == 200:
    spec_data = spec_resp.get('data') or {}
    spec_skus = sku_values(spec_data.get('sku'))
    spec_b = next((item for item in spec_skus if item.get('unique') == 'd412b0000001'), {})
    check('spec.b.price', num(spec_b.get('price')) == 92.0, spec_b.get('price'))
    check('spec.no_cost', len(find_keys(spec_data, 'cost')) == 0)
else:
    check('spec.status', False, spec_resp)

# ---------- 列表起价 ----------
list_resp = load('/tmp/d412-list.json')
list_items = [item for item in walk(list_resp) if str(item.get('product_id')) == '2' and 'price_visible' in item]
check('list.item.exists', len(list_items) > 0, len(list_items))
if list_items:
    list_item = list_items[0]
    check('list.price.min', num(list_item.get('price')) == 92.0, list_item.get('price'))
    check('list.price_visible', str(list_item.get('price_visible')) == '1', list_item.get('price_visible'))
    check('list.no_cost', len(find_keys(list_item, 'cost')) == 0)

# ---------- 购物车 ----------
cart_resp = load('/tmp/d412-cart.json')
cart_lines = [
    item for item in walk(cart_resp)
    if isinstance(item.get('productAttr'), dict)
    and item.get('productAttr', {}).get('unique') in ('2f636f067f80', 'd412b0000001')
]
check('cart.lines', len(cart_lines) >= 2, len(cart_lines))
cart_b = next((item for item in cart_lines if item.get('productAttr', {}).get('unique') == 'd412b0000001'), {})
cart_b_attr = cart_b.get('productAttr') or {}
check('cart.b.price', num(cart_b_attr.get('price')) == 92.0, cart_b_attr.get('price'))
check('cart.b.sku', '2.5kg×2包（半件）' in str(cart_b_attr.get('sku')), cart_b_attr.get('sku'))
check('cart.b.snapshot', num((cart_b_attr.get('tier_snapshot') or {}).get('unit_price')) == 92.0, cart_b_attr.get('tier_snapshot'))
check('cart.no_cost', len(find_keys(cart_resp, 'cost')) == 0)

# ---------- 订单确认 ----------
check_resp = load('/tmp/d412-checkorder.json')
check('check.status', check_resp.get('status') == 200, check_resp)
check_data = check_resp.get('data') or {}
check('check.total_price', num(check_data.get('total_price')) == 184.0, check_data.get('total_price'))
check_b = next((
    item for item in walk(check_data)
    if isinstance(item.get('productAttr'), dict)
    and item.get('productAttr', {}).get('unique') == 'd412b0000001'
), {})
check('check.b.price', num((check_b.get('productAttr') or {}).get('price')) == 92.0, (check_b.get('productAttr') or {}).get('price'))

# ---------- 下单 ----------
create_resp = load('/tmp/d412-createorder.json')
check('create.status', create_resp.get('status') == 200, create_resp)

order_product = read_text('/tmp/d412-db-orderproduct.txt')
try:
    order_sku, order_cart_sku = order_product.split('\t', 1)
except Exception:
    order_sku, order_cart_sku = '', ''
check('db.order.product_sku', order_sku == 'd412b0000001', order_sku)
check('db.order.cart_info.sku', order_cart_sku == '2.5kg×2包（半件）', order_cart_sku)
order_row = read_text('/tmp/d412-db-order.txt').split('\t')
check('db.order.pay_price', num(order_row[0]) == 184.0, order_row)
check('db.order.postage', num(order_row[1]) == 0.0, order_row)
check('db.stock.b.after', read_text('/tmp/d412-db-sku-stock.txt') == '48', read_text('/tmp/d412-db-sku-stock.txt'))
check('db.stock.product.after', read_text('/tmp/d412-db-product-stock.txt') == '148', read_text('/tmp/d412-db-product-stock.txt'))
check('db.stock.b.restored', read_text('/tmp/d412-db-sku-stock-after.txt') == '50')
check('db.stock.product.restored', read_text('/tmp/d412-db-product-stock-after.txt') == '150')

# ---------- 单规格回归 ----------
d88 = load('/tmp/d412-detail88.json').get('data') or {}
check('d88.spec_type', str(d88.get('spec_type')) == '0', d88.get('spec_type'))
check('d88.price', num(d88.get('price')) == 260.0, d88.get('price'))
check('d88.ladder', ladder(d88.get('tier_ladder')) == [(1, 260.0), (10, 247.0), (50, 234.0)], d88.get('tier_ladder'))
check('d88.no_cost', len(find_keys(d88, 'cost')) == 0)

print('SUMMARY', 'PASS' if not FAILS else 'FAIL', len(FAILS), FAILS)
sys.exit(1 if FAILS else 0)
