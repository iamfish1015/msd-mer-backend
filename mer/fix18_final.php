<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$now = date('Y-m-d H:i:s');
$ts  = time();

$pdo->prepare("UPDATE eb_store_group_order SET is_del=0, paid=0, create_time=?, msd_stage_time=? WHERE group_order_id=17")
    ->execute([$now, $ts]);
$pdo->prepare("UPDATE eb_store_order SET is_del=0, is_system_del=0, paid=0, status=0, msd_trade_stage=0, msd_quoted=1, create_time=?, msd_stage_time=? WHERE order_id=18")
    ->execute([$now, $ts]);

echo "PHP_NOW={$now} TS={$ts}\n";
echo "MYSQL_NOW=" . $pdo->query("SELECT NOW()")->fetchColumn() . "\n\n";

foreach ($pdo->query("SELECT group_order_id,group_order_sn,uid,pay_price,paid,is_del,msd_trade_stage,msd_stage_time,create_time FROM eb_store_group_order WHERE group_order_id=17")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "GROUP " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
foreach ($pdo->query("SELECT order_id,order_sn,uid,pay_price,paid,is_del,msd_trade_stage,msd_quoted,create_time FROM eb_store_order WHERE order_id=18")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "ORDER " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
