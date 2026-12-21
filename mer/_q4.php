<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true); $d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4", $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$t='eb_msd_operation_log';
foreach ($pdo->query("SHOW TABLES LIKE '%msd_operation_log%'")->fetchAll(PDO::FETCH_COLUMN) as $x) { echo "TABLE: $x\n"; $t=$x; }
echo "=== module ===\n";
foreach ($pdo->query("SELECT module, COUNT(*) c FROM $t GROUP BY module ORDER BY c DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) echo "  {$r['module']} = {$r['c']}\n";
echo "=== action ===\n";
foreach ($pdo->query("SELECT action, COUNT(*) c FROM $t GROUP BY action ORDER BY c DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) echo "  {$r['action']} = {$r['c']}\n";
echo "=== sample rows ===\n";
foreach ($pdo->query("SELECT * FROM $t ORDER BY log_id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $r) echo json_encode($r, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";