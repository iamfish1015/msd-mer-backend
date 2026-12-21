<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true); $d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4", $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tables = ['eb_meishida_ad', 'eb_system_menu'];
$sql = "-- 备份（PHP 生成，2026-12-11 后台修复前/后状态）\nSET NAMES utf8mb4;\n";
foreach ($tables as $t) {
    $create = $pdo->query("SHOW CREATE TABLE $t")->fetch(PDO::FETCH_ASSOC);
    $sql .= "\n-- Table: $t\nDROP TABLE IF EXISTS `$t`;\n" . $create['Create Table'] . ";\n";
    foreach ($pdo->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cols = array_map(fn($c) => "`$c`", array_keys($r));
        $vals = array_map(function ($v) use ($pdo) {
            if ($v === null) return 'NULL';
            return $pdo->quote((string)$v);
        }, array_values($r));
        $sql .= "INSERT INTO `$t` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n";
    }
}
file_put_contents('/root/bak-adminfix/eb_meishida_ad+system_menu-before.sql', $sql);
echo "sql bytes: " . filesize('/root/bak-adminfix/eb_meishida_ad+system_menu-before.sql') . "\n";