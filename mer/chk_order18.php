<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "=== group_order 17 ===\n";
foreach ($pdo->query("SELECT * FROM eb_store_group_order WHERE group_order_id=17")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== order 18 ===\n";
foreach ($pdo->query("SELECT order_id,group_order_id,order_sn,uid,mer_id,pay_price,paid,status,is_del,is_system_del,msd_trade_stage,msd_quoted,create_time FROM eb_store_order WHERE order_id=18")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== 订单超时配置 ===\n";
foreach ($pdo->query("SELECT config_key, value FROM eb_system_config_value WHERE config_key LIKE '%order%time%' OR config_key LIKE '%cancel%' OR config_key LIKE '%auto%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo $r['config_key'] . ' = ' . $r['value'] . "\n";
}

echo "\n=== 最近 5 分钟内的订单 ===\n";
foreach ($pdo->query("SELECT order_id,group_order_id,order_sn,uid,paid,is_del FROM eb_store_order ORDER BY order_id DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
