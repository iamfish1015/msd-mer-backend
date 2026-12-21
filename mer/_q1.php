<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4",
    $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "=== SHOW TABLES LIKE ad ===\n";
foreach ($pdo->query("SHOW TABLES LIKE '%meishida_ad%'")->fetchAll(PDO::FETCH_COLUMN) as $t) echo "  $t\n";
echo "\n=== SHOW TABLES LIKE meishida (all) ===\n";
foreach ($pdo->query("SHOW TABLES LIKE 'eb_meishida%'")->fetchAll(PDO::FETCH_COLUMN) as $t) echo "  $t\n";
echo "\n=== eb_meishida_ad structure ===\n";
foreach ($pdo->query("SHOW COLUMNS FROM eb_meishida_ad")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo "  {$c['Field']} | {$c['Type']} | null={$c['Null']} | default=" . ($c['Default'] ?? 'NULL') . " | extra={$c['Extra']}\n";
}
echo "\n=== eb_meishida_ad data ===\n";
foreach ($pdo->query("SELECT * FROM eb_meishida_ad ORDER BY ad_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n";
}