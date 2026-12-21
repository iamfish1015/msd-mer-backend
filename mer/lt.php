<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);
$out = [];
foreach ($redis->keys('merchant_user_*') as $k) {
    $jwt = substr($k, strlen('merchant_user_'));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) continue;
    $b = strtr($parts[1], '-_', '+/'); $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
    $p = json_decode(base64_decode($b), true);
    $jti = $p['jti'] ?? [];
    $uid = is_array($jti) ? (int)($jti[0] ?? 0) : (int)$jti;
    $out[] = ['uid' => $uid, 'iat' => $p['iat'] ?? 0, 'exp' => $p['exp'] ?? 0, 'jwt' => $jwt];
}
usort($out, function($a,$b){ return $b['iat'] <=> $a['iat']; });
echo "COUNT=" . count($out) . "\n";
foreach ($out as $o) echo "uid={$o['uid']} iat=" . date('Y-m-d H:i', $o['iat']) . " len=" . strlen($o['jwt']) . "\n";
// 输出 uid=18 最新 token
$found = null;
foreach ($out as $o) { if ($o['uid'] === 18) { $found = $o; break; } }
if ($found) { echo "\nTOKEN_UID18=" . $found['jwt'] . "\n"; }
else {
    // 输出全部 token 供备用
    echo "\nNO_UID18\n";
}
