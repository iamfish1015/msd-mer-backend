<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "msd_pay_test_pids = [" . (string)$pdo->query("SELECT value FROM eb_system_config_value WHERE config_key='msd_pay_test_pids'")->fetchColumn() . "]\n\n";

echo "=== 最近 8 个组单 ===\n";
foreach ($pdo->query("SELECT group_order_id,group_order_sn,uid,total_num,pay_price,paid,msd_trade_stage,create_time FROM eb_store_group_order ORDER BY group_order_id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== 最近 8 个子单（含商品）===\n";
$orders = $pdo->query("SELECT order_id,group_order_id,order_sn,uid,mer_id,pay_price,paid,is_del,msd_trade_stage,msd_quoted,create_time FROM eb_store_order ORDER BY order_id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
foreach ($orders as $o) {
    $pids = $pdo->query("SELECT product_id FROM eb_store_order_product WHERE order_id=" . (int)$o['order_id'])->fetchAll(PDO::FETCH_COLUMN);
    $o['pids'] = implode(',', $pids);
    echo json_encode($o, JSON_UNESCAPED_UNICODE) . "\n";
}
