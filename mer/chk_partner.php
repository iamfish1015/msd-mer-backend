<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4",
    $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "=== eb_meishida_region_partner 结构 ===\n";
foreach ($pdo->query("SHOW COLUMNS FROM eb_meishida_region_partner")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo "  {$c['Field']} | {$c['Type']} | null={$c['Null']} | default=" . ($c['Default'] ?? 'NULL') . "\n";
}

echo "\n=== 现有合伙人数据 ===\n";
foreach ($pdo->query("SELECT * FROM eb_meishida_region_partner ORDER BY partner_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== 相关表 ===\n";
foreach ($pdo->query("SHOW TABLES LIKE 'eb_meishida_region%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    echo "  {$t}\n";
}
