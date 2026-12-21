#!/usr/bin/env python3
# D-421 商家商品接口断言：创建多规格 → 档位价/冻品/视频 → 上架 → C 端 → 更新 → 下架 → 越权
import json
import os
import sys
import time
import urllib.error
import urllib.request

BASE = 'https://test.mer.simadongpin.com'
TOKEN = os.environ.get('TOKEN', '')
IMAGE = BASE + '/uploads/meishida/305.jpg'
VIDEO = BASE + '/uploads/meishida/demo-product.mp4'
FAILS = []


def api(method, path, body=None):
    data = json.dumps(body).encode('utf-8') if body is not None else None
    req = urllib.request.Request(
        BASE + path,
        data=data,
        method=method,
        headers={'X-Token': TOKEN, 'Content-Type': 'application/json'},
    )
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return json.loads(resp.read().decode('utf-8'))
    except urllib.error.HTTPError as exc:
        try:
            return json.loads(exc.read().decode('utf-8'))
        except Exception:
            return {'status': exc.code, 'message': str(exc)}
    except Exception as exc:
        return {'status': -1, 'message': str(exc)}


def check(name, cond, detail=''):
    if cond:
        print('PASS', name)
    else:
        print('FAIL', name, repr(detail)[:300])
        FAILS.append(name)


def sku_values(sku):
    return list(sku.values()) if isinstance(sku, dict) else list(sku or [])


if not TOKEN:
    print('FAIL token missing')
    sys.exit(1)

name = 'D-421 多规格测试商品 ' + str(int(time.time()))
payload = {
    'mer_id': 2,
    'store_name': name,
    'store_info': 'D-421 后端断言用',
    'image': IMAGE,
    'slider_image': [IMAGE],
    'cate_id': 14,
    'unit_name': '件',
    'keyword': 'D421测试',
    'spec_type': 1,
    'type': 0,
    'is_show': 0,
    'delivery_way': '1',
    'delivery_free': 1,
    'temp_id': 0,
    'pay_limit': 0,
    'is_price_negotiable': 0,
    'extension_type': 0,
    'video_link': VIDEO,
    'attr': [
        {'value': '包装', 'detail': [{'value': '测试整件'}, {'value': '测试半件'}]},
    ],
    'attrValue': [
        {'detail': ['测试整件'], 'price': 100, 'ot_price': 100, 'cost': 0, 'stock': 10,
         'image': IMAGE, 'is_default_select': 1, 'is_show': 1},
        {'detail': ['测试半件'], 'price': 50, 'ot_price': 50, 'cost': 0, 'stock': 5,
         'image': IMAGE, 'is_default_select': 0, 'is_show': 1},
    ],
    'tier_prices': [
        {'sku': '测试整件', 'customer_type': 'restaurant', 'min_qty': 1, 'price': 95},
        {'sku': '测试整件', 'customer_type': 'restaurant', 'min_qty': 10, 'price': 90},
        {'sku': '测试半件', 'customer_type': 'restaurant', 'min_qty': 1, 'price': 48},
    ],
    'frozen_attrs': {
        'variety': '巴沙鱼', 'brand_name': '测试品牌', 'shelf_life': '12个月',
        'storage_temp': '-18℃以下', 'standard_no': '', 'exec_standard': '', 'glaze_rate': '',
    },
}

api('POST', '/api/user/cart/clear', {})
before = api('GET', '/api/meishida/merchant/product/lst?page=1&limit=5')
check('lst.before', before.get('status') == 200 and (before.get('data') or {}).get('mer_id') == 2, before)

create = api('POST', '/api/meishida/merchant/product/create', payload)
check('create.status', create.get('status') == 200, create)
pid = int((create.get('data') or {}).get('product_id') or 0)
try:
    with open('/tmp/d421-pid.txt', 'w') as f:
        f.write(str(pid))
except Exception:
    pass
check('create.product_id', pid > 0, pid)
if pid <= 0:
    print('SUMMARY FAIL', len(FAILS), FAILS)
    sys.exit(1)

detail = api('GET', f'/api/meishida/merchant/product/detail/{pid}')
dd = detail.get('data') or {}
check('detail.status', detail.get('status') == 200, detail)
check('detail.spec_type', str(dd.get('spec_type')) == '1', dd.get('spec_type'))
check('detail.attr', len(dd.get('attr') or []) == 1, len(dd.get('attr') or []))
check('detail.skus', len(dd.get('attrValue') or []) == 2, len(dd.get('attrValue') or []))
check('detail.tiers', len(dd.get('tier_prices') or []) == 3, len(dd.get('tier_prices') or []))
frozen_count = len([v for v in (dd.get('frozen_attrs') or {}).values() if v])
check('detail.frozen', frozen_count == 4, frozen_count)
check('detail.video', dd.get('video_link') == VIDEO, dd.get('video_link'))

publish = api('POST', f'/api/meishida/merchant/product/publish/{pid}', {})
check('publish.status', publish.get('status') == 200, publish)

cend = api('GET', f'/api/store/product/detail/{pid}')
cd = cend.get('data') or {}
check('cend.status', cend.get('status') == 200, cend)
check('cend.spec_type', str(cd.get('spec_type')) == '1', cd.get('spec_type'))
check('cend.price.default', float(cd.get('price') or 0) == 95.0, cd.get('price'))
skus = sku_values(cd.get('sku'))
sku_a = next((s for s in skus if s.get('sku') == '测试整件'), {})
sku_b = next((s for s in skus if s.get('sku') == '测试半件'), {})
check('cend.a.price', float(sku_a.get('price') or 0) == 95.0, sku_a.get('price'))
check('cend.b.price', float(sku_b.get('price') or 0) == 48.0, sku_b.get('price'))
check('cend.frozen', len(cd.get('frozen_attrs') or []) == 4, len(cd.get('frozen_attrs') or []))
check('cend.video', cd.get('video_link') == VIDEO, cd.get('video_link'))
a_unique = str(sku_a.get('unique') or '')

cart_create = api('POST', '/api/user/cart/create', {
    'product_id': pid, 'product_attr_unique': a_unique, 'cart_num': 1, 'product_type': 0, 'is_new': 0,
})
check('cart.create', cart_create.get('status') == 200, cart_create)
cart = api('GET', '/api/user/cart/lst')
cart_line = None
for group in (cart.get('data') or {}).get('list') or []:
    for item in group.get('list') or []:
        if str(item.get('product_id')) == str(pid) and (item.get('productAttr') or {}).get('unique') == a_unique:
            cart_line = item
check('cart.line', bool(cart_line), cart_line)
check('cart.price', cart_line and float((cart_line.get('productAttr') or {}).get('price') or 0) == 95.0,
      (cart_line or {}).get('productAttr', {}).get('price'))

payload2 = json.loads(json.dumps(payload))
payload2['attrValue'][0]['price'] = 110
payload2['attrValue'][0]['ot_price'] = 110
payload2['tier_prices'][0]['price'] = 105
payload2['tier_prices'][1]['price'] = 100
payload2['frozen_attrs']['brand_name'] = '测试品牌2'
payload2['video_link'] = VIDEO
update = api('POST', f'/api/meishida/merchant/product/update/{pid}', payload2)
check('update.status', update.get('status') == 200, update)
detail2 = api('GET', f'/api/meishida/merchant/product/detail/{pid}')
dd2 = detail2.get('data') or {}
check('update.sku.price', float((dd2.get('attrValue') or [{}])[0].get('price') or 0) == 110.0,
      (dd2.get('attrValue') or [{}])[0].get('price'))
tier_a2 = next((t for t in (dd2.get('tier_prices') or [])
                if t.get('sku') == '测试整件' and int(t.get('min_qty') or 0) == 1), {})
check('update.tier.price', float(tier_a2.get('price') or 0) == 105.0, tier_a2.get('price'))
check('update.frozen.brand', (dd2.get('frozen_attrs') or {}).get('brand_name') == '测试品牌2',
      (dd2.get('frozen_attrs') or {}).get('brand_name'))

api('POST', f'/api/meishida/merchant/product/publish/{pid}', {})
cend2 = api('GET', f'/api/store/product/detail/{pid}')
cd2 = cend2.get('data') or {}
skus2 = sku_values(cd2.get('sku'))
sku_a2 = next((s for s in skus2 if s.get('sku') == '测试整件'), {})
check('cend.update.price', float(sku_a2.get('price') or 0) == 105.0, sku_a2.get('price'))

offline = api('POST', f'/api/meishida/merchant/product/offline/{pid}', {})
check('offline.status', offline.get('status') == 200, offline)
cend3 = api('GET', f'/api/store/product/detail/{pid}')
check('offline.cend.hidden', cend3.get('status') != 200, cend3)

cross = api('POST', '/api/meishida/merchant/product/update/54', payload2)
check('cross_merchant.denied', cross.get('status') != 200, cross)

api('POST', '/api/user/cart/clear', {})
print('SUMMARY ' + ('PASS' if not FAILS else 'FAIL') + ' total_fail=' + str(len(FAILS)), FAILS)
sys.exit(1 if FAILS else 0)
