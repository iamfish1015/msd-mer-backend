<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true); $d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4", $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo "=== count ===\n"; echo $pdo->query("SELECT COUNT(*) FROM eb_system_menu")->fetchColumn()."\n";
echo "=== rows containing 每食达 / meishida (any col) ===\n";
$rows = $pdo->query("SELECT menu_id,pid,menu_name,path,route,sort,is_show FROM eb_system_menu ORDER BY pid, sort, menu_id")->fetchAll(PDO::FETCH_ASSOC);
$n=0;
foreach ($rows as $r) { if (mb_strpos($r['menu_name'].$r['path'].$r['route'], 'meishida') !== false || mb_strpos($r['menu_name'], '每食达') !== false || mb_strpos($r['menu_name'],'佣金')!==false) { echo implode(' | ', [$r['menu_id'], $r['pid'], $r['menu_name'], $r['path'], $r['route'], $r['sort'], $r['is_show']])."\n"; $n++; } }
echo "matched $n\n";