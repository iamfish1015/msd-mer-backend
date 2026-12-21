<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "NOW=" . date('Y-m-d H:i:s') . "\n\n";

echo "=== 待支付订单（uid 2/12，is_del=0，paid=0）===\n";
foreach ($pdo->query("SELECT o.order_id,o.group_order_id,o.order_sn,o.uid,o.pay_price,o.paid,o.is_del,o.msd_trade_stage,o.msd_quoted,g.is_del AS g_del,g.msd_trade_stage AS g_stage,o.create_time
    FROM eb_store_order o LEFT JOIN eb_store_group_order g ON g.group_order_id=o.group_order_id
    WHERE o.uid IN (2,12) AND o.paid=0 ORDER BY o.order_id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
