<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$groups = [15, 16];
$in = implode(',', $groups);

// 放行：跳过卖家定价，标记已报价，恢复未删除
$pdo->exec("UPDATE eb_store_order SET msd_trade_stage=0, msd_quoted=1, is_del=0 WHERE group_order_id IN ({$in})");
$pdo->exec("UPDATE eb_store_group_order SET msd_trade_stage=0, is_del=0 WHERE group_order_id IN ({$in})");

echo "=== 放行后组单 ===\n";
foreach ($pdo->query("SELECT group_order_id,group_order_sn,pay_price,paid,msd_trade_stage FROM eb_store_group_order WHERE group_order_id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
echo "\n=== 放行后子单 ===\n";
foreach ($pdo->query("SELECT order_id,group_order_id,order_sn,mer_id,pay_price,paid,is_del,msd_trade_stage,msd_quoted FROM eb_store_order WHERE group_order_id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
