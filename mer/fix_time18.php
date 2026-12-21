<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// 注意：容器 MySQL 时区为 UTC，必须用 PHP 的 date()（Asia/Shanghai）写入
$now = date('Y-m-d H:i:s');
$pdo->prepare("UPDATE eb_store_group_order SET create_time=? WHERE group_order_id=17")->execute([$now]);
$pdo->prepare("UPDATE eb_store_order SET create_time=? WHERE order_id=18")->execute([$now]);

echo "NOW_PHP={$now}\n";
echo "MYSQL_NOW=" . $pdo->query("SELECT NOW()")->fetchColumn() . "\n\n";

foreach ($pdo->query("SELECT group_order_id,group_order_sn,uid,pay_price,paid,is_del,create_time FROM eb_store_group_order WHERE group_order_id=17")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "GROUP " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
foreach ($pdo->query("SELECT order_id,order_sn,uid,pay_price,paid,is_del,create_time FROM eb_store_order WHERE order_id=18")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "ORDER " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
