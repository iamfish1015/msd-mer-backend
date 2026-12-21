<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO(
    "mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'],
    $db['PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$rows = $pdo->query("SELECT config_key, LENGTH(value) AS l FROM eb_system_config_value WHERE config_key LIKE '%pay_%' ORDER BY config_key")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) echo $r['config_key'] . ' len=' . $r['l'] . PHP_EOL;
echo '---- values (non-secret) ----' . PHP_EOL;
$rows2 = $pdo->query("SELECT config_key, value FROM eb_system_config_value WHERE config_key IN ('pay_routine_mchid','pay_routine_appid','pay_routine_appsecret','pay_weixin_mchid','pay_weixin_appid','pay_routine_serial_no','pay_weixin_serial_no')")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows2 as $r) {
    $v = trim((string)$r['value']);
    if (strlen($v) > 60) $v = substr($v, 0, 60) . '...(len ' . strlen($r['value']) . ')';
    echo $r['config_key'] . ' = ' . $v . PHP_EOL;
}
