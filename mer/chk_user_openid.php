<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$ucols = $pdo->query("SHOW COLUMNS FROM eb_user")->fetchAll(PDO::FETCH_COLUMN);
echo "USER_COLS=" . implode(',', array_filter($ucols, fn($c) => preg_match('/wechat|openid|uid|phone|nickname/i', $c))) . "\n";

$rows = $pdo->query("SELECT uid, nickname, phone FROM eb_user ORDER BY uid ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) echo "USER " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";

echo "--- wechat_user 有 routine_openid 的记录 ---\n";
$w = $pdo->query("SELECT wechat_user_id, routine_openid, user_type FROM eb_wechat_user WHERE routine_openid IS NOT NULL AND routine_openid <> '' LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
foreach ($w as $r) echo json_encode(['id'=>$r['wechat_user_id'],'openid'=>substr($r['routine_openid'],0,12).'...'], JSON_UNESCAPED_UNICODE) . "\n";
if (!$w) echo "NONE\n";
