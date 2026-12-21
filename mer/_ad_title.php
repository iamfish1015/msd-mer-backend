<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true); $d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4", $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("UPDATE eb_meishida_ad SET title='商家入驻 · 中国邮政战略合作', link_value='/pages/meishida-merchant/merchant-guide', update_time=NOW() WHERE ad_id=11");
$pdo->exec("UPDATE eb_meishida_ad SET title='每食达 · 冻品直供 一件起批', update_time=NOW() WHERE ad_id=12");
echo "titles updated\n";
foreach ($pdo->query("SELECT ad_id,position,title,image,status FROM eb_meishida_ad WHERE position IN ('splash','cate') ORDER BY ad_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
  echo "  {$r['ad_id']} | {$r['position']} | {$r['title']} | {$r['image']} | st={$r['status']}\n";
}