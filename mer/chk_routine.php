<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO(
    "mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'],
    $db['PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$rows = $pdo->query("SELECT config_key, value FROM eb_system_config_value WHERE config_key LIKE '%routine%' OR config_key LIKE '%appid%' OR config_key LIKE '%appsecret%' ORDER BY config_key")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    $v = trim((string)$r['value']);
    if (strlen($v) > 40) $v = substr($v, 0, 40) . '...(' . strlen($r['value']) . ')';
    echo $r['config_key'] . ' = [' . $v . ']' . PHP_EOL;
}
echo '---- v3/open flags ----' . PHP_EOL;
$rows2 = $pdo->query("SELECT config_key, value FROM eb_system_config_value WHERE config_key IN ('pay_routine_open','pay_routine_type','pay_weixin_open','pay_weixin_type','pay_wechat_type','pay_routine_key','pay_weixin_key','wechat_share_open') ORDER BY config_key")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows2 as $r) {
    $v = trim((string)$r['value']);
    echo $r['config_key'] . ' = [' . $v . ']' . PHP_EOL;
}
