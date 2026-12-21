<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "=== UID 2 / 12 / 18 用户信息 ===\n";
foreach ([2, 12, 18] as $uid) {
    $u = $pdo->query("SELECT uid, nickname, phone, wechat_user_id FROM eb_user WHERE uid={$uid}")->fetch(PDO::FETCH_ASSOC);
    if (!$u) { echo "uid={$uid} 不存在\n"; continue; }
    $wxId = (int)$u['wechat_user_id'];
    $w = $wxId ? $pdo->query("SELECT wechat_user_id, routine_openid, user_type FROM eb_wechat_user WHERE wechat_user_id={$wxId}")->fetch(PDO::FETCH_ASSOC) : null;
    $openid = $w && $w['routine_openid'] ? substr($w['routine_openid'], 0, 14) . '...' : 'NONE';
    echo "uid={$uid} nickname=" . ($u['nickname'] ?: '-') . " phone=" . ($u['phone'] ?: '-')
       . " wechat_user_id={$wxId} routine_openid={$openid}\n";
}

echo "\n=== uid=12 的订单 ===\n";
$rows = $pdo->query("SELECT order_id,order_sn,uid,pay_price,paid,is_del,msd_trade_stage,create_time FROM eb_store_order WHERE uid=12 ORDER BY order_id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
if (!$rows) echo "  (无订单)\n";
foreach ($rows as $r) echo "  " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
