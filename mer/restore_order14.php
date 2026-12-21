<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$gcols = $pdo->query("SHOW COLUMNS FROM eb_store_group_order")->fetchAll(PDO::FETCH_COLUMN);
echo "GROUP_COLS=" . implode(',', array_filter($gcols, fn($c) => preg_match('/del|paid|status|stage/i', $c))) . "\n";

// 恢复订单 #14
$pdo->exec("UPDATE eb_store_order SET is_del=0 WHERE order_id=14");
$hasSysDel = in_array('is_system_del', $pdo->query("SHOW COLUMNS FROM eb_store_order")->fetchAll(PDO::FETCH_COLUMN));
if ($hasSysDel) $pdo->exec("UPDATE eb_store_order SET is_system_del=0 WHERE order_id=14");
if (in_array('is_del', $gcols)) {
    $pdo->exec("UPDATE eb_store_group_order SET is_del=0 WHERE group_order_id=14");
}

echo "\n=== 恢复后 ===\n";
foreach ($pdo->query("SELECT order_id,order_sn,uid,pay_price,paid,status,is_del,msd_trade_stage,msd_quoted FROM eb_store_order WHERE order_id=14")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "ORDER " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
foreach ($pdo->query("SELECT group_order_id,group_order_sn,uid,pay_price,paid,msd_trade_stage FROM eb_store_group_order WHERE group_order_id=14")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "GROUP " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
