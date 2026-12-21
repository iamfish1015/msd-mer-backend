<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$prefix = $db['PREFIX'] ?? 'eb_';
$dsn = "mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4";
$pdo = new PDO($dsn, $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tables = $pdo->query("SHOW TABLES LIKE '{$prefix}system_config%'")->fetchAll(PDO::FETCH_COLUMN);
echo "tables=", implode(',', $tables), PHP_EOL;
foreach ($tables as $t) {
    $cols = $pdo->query("SHOW COLUMNS FROM {$t}")->fetchAll(PDO::FETCH_COLUMN);
    echo "{$t} cols=", implode(',', $cols), PHP_EOL;
    $keyCol = in_array('config_key', $cols) ? 'config_key' : (in_array('key', $cols) ? 'key' : '');
    if (!$keyCol) continue;
    $rows = $pdo->query("SELECT {$keyCol} AS k, LENGTH(value) AS l FROM {$t} WHERE {$keyCol} LIKE 'pay_weixin%' OR {$keyCol} LIKE 'pay_alipay%'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) echo "  {$r['k']} len={$r['l']}", PHP_EOL;
}
