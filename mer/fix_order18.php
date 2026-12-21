<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// 修复组单 17：is_del=0，时间改为当前
$pdo->exec("UPDATE eb_store_group_order SET is_del=0, create_time=NOW() WHERE group_order_id=17");
$pdo->exec("UPDATE eb_store_order SET is_del=0, is_system_del=0, create_time=NOW() WHERE order_id=18");

echo "=== 修复后 group_order 17 ===\n";
foreach ($pdo->query("SELECT group_order_id,group_order_sn,uid,pay_price,paid,is_del,msd_trade_stage,create_time FROM eb_store_group_order WHERE group_order_id=17")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
echo "\n=== 修复后 order 18 ===\n";
foreach ($pdo->query("SELECT order_id,group_order_id,order_sn,uid,pay_price,paid,is_del,msd_trade_stage,msd_quoted,create_time FROM eb_store_order WHERE order_id=18")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

// 顺带检查 uid=2 的两单组单是否也被删
echo "\n=== uid=2 组单 15/16 状态 ===\n";
foreach ($pdo->query("SELECT group_order_id,group_order_sn,uid,pay_price,paid,is_del,msd_trade_stage FROM eb_store_group_order WHERE group_order_id IN (15,16)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
