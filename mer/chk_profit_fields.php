<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4",
    $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "=== 商品表成本/价格相关字段 ===\n";
foreach ($pdo->query("SHOW COLUMNS FROM eb_store_product")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    if (preg_match('/cost|price|profit|supply/i', $c['Field'])) echo "  {$c['Field']} | {$c['Type']}\n";
}

echo "\n=== SKU 表价格相关字段 ===\n";
foreach ($pdo->query("SHOW COLUMNS FROM eb_store_product_attr_value")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    if (preg_match('/cost|price|profit|supply|ot_price/i', $c['Field'])) echo "  {$c['Field']} | {$c['Type']}\n";
}

echo "\n=== 区域服务费表结构 region_fee ===\n";
foreach ($pdo->query("SHOW COLUMNS FROM eb_meishida_region_fee")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo "  {$c['Field']} | {$c['Type']} | default=" . ($c['Default'] ?? 'NULL') . "\n";
}
echo "\n=== region_fee 数据 ===\n";
foreach ($pdo->query("SELECT * FROM eb_meishida_region_fee LIMIT 10")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "  " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== region_bill 结构（字段名）===\n";
$cols = $pdo->query("SHOW COLUMNS FROM eb_meishida_region_bill")->fetchAll(PDO::FETCH_COLUMN);
echo "  " . implode(',', $cols) . "\n";
echo "\n=== region_bill 最近记录 ===\n";
foreach ($pdo->query("SELECT * FROM eb_meishida_region_bill ORDER BY bill_id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo "  " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== 佣金/分润现有配置表 ===\n";
foreach ($pdo->query("SHOW TABLES LIKE 'eb_meishida_%profit%'")->fetchAll(PDO::FETCH_COLUMN) as $t) echo "  {$t}\n";
foreach ($pdo->query("SHOW TABLES LIKE 'eb_meishida_%commission%'")->fetchAll(PDO::FETCH_COLUMN) as $t) echo "  {$t}\n";
