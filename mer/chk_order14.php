<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

function dump($pdo, $sql, $want) {
    try {
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) { echo "  (空)\n"; return; }
        foreach ($rows as $r) {
            $out = [];
            foreach ($want as $k) if (array_key_exists($k, $r)) $out[$k] = $r[$k];
            echo "  " . json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
        }
    } catch (\Throwable $e) { echo "  ERR: " . $e->getMessage() . "\n"; }
}

echo "=== 组单 eb_store_group_order 最近5条 ===\n";
dump($pdo, "SELECT * FROM eb_store_group_order ORDER BY group_order_id DESC LIMIT 5",
    ['group_order_id','group_order_sn','uid','total_num','total_price','pay_price','paid','msd_trade_stage','create_time']);

echo "\n=== 子单 eb_store_order 最近5条 ===\n";
dump($pdo, "SELECT * FROM eb_store_order ORDER BY order_id DESC LIMIT 5",
    ['order_id','group_order_id','order_sn','uid','mer_id','total_num','pay_price','paid','status','refund_status','is_del','msd_trade_stage','msd_quoted','create_time']);

echo "\n=== 商品 195 ===\n";
dump($pdo, "SELECT * FROM eb_store_product WHERE product_id=195",
    ['product_id','store_name','price','is_show','is_del','status']);
