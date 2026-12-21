<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$want = ['uid','account','nickname','phone','status','wechat_user_id','create_time','last_time'];
foreach ([2, 12] as $uid) {
    $u = $pdo->query("SELECT * FROM eb_user WHERE uid={$uid}")->fetch(PDO::FETCH_ASSOC);
    if (!$u) { echo "uid={$uid} 不存在\n"; continue; }
    $o = [];
    foreach ($want as $k) if (array_key_exists($k, $u)) $o[$k] = $u[$k];
    echo "uid={$uid} " . json_encode($o, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== wechat_user 1/8/13 ===\n";
foreach ($pdo->query("SELECT wechat_user_id, openid, routine_openid, user_type FROM eb_wechat_user WHERE wechat_user_id IN (1,8,13)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n=== 重复 openid ===\n";
foreach ($pdo->query("SELECT routine_openid, COUNT(*) c FROM eb_wechat_user WHERE routine_openid IS NOT NULL AND routine_openid<>'' GROUP BY routine_openid HAVING c>1 LIMIT 5")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
echo "(以上为空=无重复)\n";
