<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO(
    "mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'],
    $db['PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$rows = $pdo->query("SELECT config_key, value FROM eb_system_config_value WHERE config_key LIKE '%service%' OR config_key LIKE '%sp_%' OR config_key LIKE '%sub_%' ORDER BY config_key")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    $v = trim((string)$r['value']);
    if (strlen($v) > 50) $v = substr($v, 0, 50) . '...(' . strlen($r['value']) . ')';
    echo $r['config_key'] . ' = [' . $v . ']' . PHP_EOL;
}
