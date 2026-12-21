#!/usr/bin/env python3
# D-388: 迁库补 4 商品（SC0011/SC0044/SC0049/SC0072）下架态迁入 + cost + 四档价
import csv, secrets, json
from decimal import Decimal, ROUND_HALF_UP

def rd(x): return Decimal(str(x)).quantize(Decimal('0.01'), rounding=ROUND_HALF_UP)

rows = {}
with open('/tmp/zztx-v2.csv', encoding='gbk') as f:
    r = csv.reader(f)
    next(r)
    for row in r:
        if len(row) > 58:
            code = (row[1] or '').strip()
            if code: rows[code] = row

# code -> (template_pid, cate_id, mer_id, mer_cate_id, placeholder image basename)
CONF = {
    'SC0011': (35, 14, 2, 38, '425.jpg'),
    'SC0044': (51, 21, 2, 38, '455.jpg'),
    'SC0049': (54, 20, 3, 42, '458.jpg'),
    'SC0072': (98, 19, 8, 52, '463.jpg'),
}

PROD_COLS = ['product_id','mer_id','store_name','store_info','keyword','bar_code','brand_id','is_show','status','is_del','mer_status','cate_id','unit_name','sort','`rank`','sales','price','cost','ot_price','stock','is_hot','is_benefit','is_best','is_new','is_good','product_type','ficti','browse','code_path','video_link','temp_id','spec_type','extension_type','refusal','rate','reply_count','give_coupon_ids','is_gift_bag','create_time','care_count','is_used','old_product_id','image','slider_image','guarantee_template_id','once_max_count','once_min_count','integral_rate','integral_total','integral_price_total','labels','delivery_way','delivery_free','type','extend','pay_limit','svip_price_type','member_price_setting','svip_price','mer_svip_status','param_temp_id','refund_switch','`delete`','mer_form_id','good_ids','auto_on_time','auto_off_time','active_id','cate_hot','bar_code_number','custom_temp_id','activity_label_ids','is_price_negotiable','price_negotiable_text']

def q(s): return s.replace('\\', '\\\\').replace("'", "''")

LADDER = [(1,'1.00'),(10,'0.95'),(50,'0.90')]

sql = []
sql.append('-- D-388: 迁库补 4 商品（下架态迁入 is_show=0，同品牌同品类占位图）')
sql.append('-- 回滚: DELETE 相关 5 表行（按下方断言输出的新 product_id）')
new_pids_note = []

for code, (tmpl, cate, mer, mcate, img) in CONF.items():
    row = rows[code]
    name = (row[0] or '').strip()
    op = rd(row[31].strip())
    retail = rd(row[43].strip())
    cost = rd(row[47].strip())
    info = f'{name}，冷链冻品，整件发货。'
    img_full = f'https://test.mer.simadongpin.com/uploads/meishida/{img}'
    img_rel = f'/uploads/meishida/{img}'
    uni = secrets.token_hex(6)
    sql.append(f'-- ===== {code} {name} (template pid={tmpl})')
    # 1. product 主行：复制模板行，覆盖关键字段
    sel = []
    for c in PROD_COLS:
        col = c.strip('`')
        if col == 'product_id': sel.append('NULL')
        elif col == 'store_name': sel.append(f"'{q(name)}'")
        elif col == 'store_info': sel.append(f"'{q(info)}'")
        elif col == 'is_show': sel.append('0')
        elif col == 'cate_id': sel.append(str(cate))
        elif col == 'mer_id': sel.append(str(mer))
        elif col == 'price': sel.append(f"{retail}")
        elif col == 'ot_price': sel.append(f"{retail}")
        elif col == 'cost': sel.append(f"{cost}")
        elif col == 'image': sel.append(f"'{img_full}'")
        elif col == 'slider_image': sel.append(f"'{img_full}'")
        else: sel.append(f'p.`{col}`')
    sql.append(f"INSERT INTO eb_store_product ({','.join(PROD_COLS)}) SELECT {','.join(sel)} FROM eb_store_product p WHERE p.product_id={tmpl} AND p.is_del=0;")
    sql.append('SET @pid := LAST_INSERT_ID();')
    # 2. attr_value 单 SKU
    sql.append(f"INSERT INTO eb_store_product_attr_value (product_id, detail, sku, stock, sales, image, bar_code, cost, ot_price, price, volume, weight, type, extension_one, extension_two, `unique`, svip_price, library_id, bar_code_number, is_default_select, is_show, settlement_price) VALUES (@pid, '[]', '', 100, 0, '{img_full}', '{code}', {cost}, {retail}, {retail}, 0, 0, 0, 0, 0, '{uni}', 0, 0, '', 0, 1, 0);")
    # 3. attr_result
    av = {"detail":[],"price":float(retail),"ot_price":float(retail),"cost":float(cost),"stock":100,"sales":0,"image":img_rel,"bar_code":code,"weight":0,"volume":0,"svip_price":0,"extension_one":0,"extension_two":0}
    result = json.dumps({"attr":[],"attrValue":[av],"params":[]}, ensure_ascii=False, separators=(',',':'))
    sql.append(f"INSERT INTO eb_store_product_attr_result (product_id, result, change_time, type) VALUES (@pid, '{q(result)}', UNIX_TIMESTAMP(), 0);")
    # 4. content
    sql.append(f"INSERT INTO eb_store_product_content (product_id, content, type) VALUES (@pid, '{q(info)}', 0);")
    # 5. spu
    sql.append(f"INSERT INTO eb_store_spu (mer_id, product_id, product_type, activity_id, status, store_name, ot_price, keyword, price, `rank`, create_time, temp_id, sort, star, image, is_del, mer_labels, sys_labels) VALUES ({mer}, @pid, 0, 0, 1, '{q(name)}', {retail}, '', {retail}, 0, NOW(), 0, 0, 1, '{img_rel}', 0, '', '');")
    # 6. cate
    sql.append(f"INSERT INTO eb_store_product_cate (product_id, mer_cate_id, mer_id) VALUES (@pid, {mcate}, {mer});")
    # 7. 四档价 x3 档（公式同 D-387：restaurant=零售, chain=订货, canteen=订*0.98, wholesale=订*0.96；折扣 1.00/0.95/0.90）
    vals = []
    for ctype, anchor in [('restaurant', retail), ('chain', op), ('canteen', op * Decimal('0.98')), ('wholesale', op * Decimal('0.96'))]:
        for mq, disc in LADDER:
            p = rd(Decimal(str(anchor)) * Decimal(disc))
            vals.append(f"(@pid, '', '{ctype}', {mq}, {p}, 1)")
    sql.append('INSERT INTO eb_product_tier_price (product_id, attr_unique, customer_type, min_qty, price, price_version) VALUES ' + ','.join(vals) + ';')
    new_pids_note.append(code)

sql.append('''
-- ===== 断言 =====
SELECT 'total' chk, COUNT(*) v, SUM(is_show=1) shown, SUM(is_show=0) hidden FROM eb_store_product WHERE is_del=0;
SELECT v.bar_code code, p.product_id pid, p.is_show, p.mer_id, p.cate_id, p.cost p_cost, v.cost a_cost, p.price, v.price a_price, v.`unique` FROM eb_store_product p JOIN eb_store_product_attr_value v ON v.product_id=p.product_id WHERE v.bar_code IN ('SC0011','SC0044','SC0049','SC0072') AND p.is_del=0;
SELECT v.bar_code code, t.customer_type, GROUP_CONCAT(CONCAT(t.min_qty,'=',t.price) ORDER BY t.min_qty) ladder FROM eb_product_tier_price t JOIN eb_store_product_attr_value v ON v.product_id=t.product_id WHERE v.bar_code IN ('SC0011','SC0044','SC0049','SC0072') GROUP BY v.bar_code, t.customer_type ORDER BY v.bar_code, t.customer_type;
SELECT v.bar_code code, (SELECT COUNT(*) FROM eb_store_product_cate c WHERE c.product_id=p.product_id) cate_rows, (SELECT COUNT(*) FROM eb_store_spu s WHERE s.product_id=p.product_id) spu_rows, (SELECT COUNT(*) FROM eb_store_product_content c WHERE c.product_id=p.product_id) content_rows, (SELECT COUNT(*) FROM eb_store_product_attr_result r WHERE r.product_id=p.product_id) result_rows FROM eb_store_product p JOIN eb_store_product_attr_value v ON v.product_id=p.product_id WHERE v.bar_code IN ('SC0011','SC0044','SC0049','SC0072');
SELECT 'tier_lt_cost' chk, v.bar_code, t.customer_type, t.min_qty, t.price, p.cost FROM eb_product_tier_price t JOIN eb_store_product p ON p.product_id=t.product_id JOIN eb_store_product_attr_value v ON v.product_id=p.product_id WHERE v.bar_code IN ('SC0011','SC0044','SC0049','SC0072') AND t.price < p.cost AND p.cost > 0;
''')

open('/tmp/d388.sql','w',encoding='utf-8').write('\n'.join(sql) + '\n')
print('SQL lines:', len(sql), '| products:', ','.join(new_pids_note))
