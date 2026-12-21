<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4",
    $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['eb_meishida_promo_popup','eb_meishida_promo_topic'] as $t) {
  echo "=== $t structure ===\n";
  foreach ($pdo->query("SHOW COLUMNS FROM $t")->fetchAll(PDO::FETCH_ASSOC) as $c) echo "  {$c['Field']} | {$c['Type']} | default=" . ($c['Default'] ?? 'NULL') . "\n";
  echo "\n--- data ---\n";
  foreach ($pdo->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC) as $r) echo json_encode($r, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n";
  echo "\n";
}