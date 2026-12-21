<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true); $d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4", $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ($pdo->query("SHOW TABLES LIKE '%system_menus%'")->fetchAll(PDO::FETCH_COLUMN) as $t) echo "TABLE $t\n";
foreach ($pdo->query("SHOW TABLES LIKE 'eb_system_menu%'")->fetchAll(PDO::FETCH_COLUMN) as $t) echo "TABLE $t\n";