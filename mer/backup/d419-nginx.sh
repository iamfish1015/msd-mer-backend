#!/bin/bash
# D-419 test 站 nginx：静态资源后缀补 mp4/webm/mov/m4v，使商品视频可按 video/mp4 访问
# 仅 test 站；生产配置不动。回滚：还原 /tmp/d417/test.mer.conf.bak 后 nginx -s reload
set -e
CONF=/opt/1panel/www/conf.d/test.mer.simadongpin.com.conf
mkdir -p /tmp/d417
cp "$CONF" /tmp/d417/test.mer.conf.bak
python3 - <<'PY'
p = '/opt/1panel/www/conf.d/test.mer.simadongpin.com.conf'
s = open(p, encoding='utf-8').read()
old = r'location ~* \.(js|css|png|jpe?g|gif|ico|svg|woff2?|ttf|eot|map|webp)$ {'
new = r'location ~* \.(js|css|png|jpe?g|gif|ico|svg|woff2?|ttf|eot|map|webp|mp4|webm|mov|m4v)$ {'
if old not in s:
    raise SystemExit('target regex not found')
open(p, 'w', encoding='utf-8').write(s.replace(old, new, 1))
print('regex_patched')
PY
docker exec 1Panel-openresty-sifG nginx -t
docker exec 1Panel-openresty-sifG nginx -s reload
