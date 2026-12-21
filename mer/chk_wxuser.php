<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$cols = $pdo->query("SHOW COLUMNS FROM eb_wechat_user")->fetchAll(PDO::FETCH_COLUMN);
echo "COLS=" . implode(',', $cols) . "\n";
$rows = $pdo->query("SELECT * FROM eb_wechat_user LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    $out = [];
    foreach ($r as $k => $v) { if (in_array($k, ['openid','userid','uid','user_type','nickname','id','phone'])) $out[$k] = $v; }
    echo json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
}
