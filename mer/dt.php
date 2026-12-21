<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);
$map = [];
foreach ($redis->keys('merchant_user_*') as $k) {
    $jwt = substr($k, strlen('merchant_user_'));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) continue;
    $b = strtr($parts[1], '-_', '+/'); $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
    $p = json_decode(base64_decode($b), true);
    $jti = $p['jti'] ?? [];
    $uid = is_array($jti) ? (int)($jti[0] ?? 0) : (int)$jti;
    $iat = (int)($p['iat'] ?? 0);
    if (!isset($map[$uid]) || $iat > $map[$uid]['iat']) $map[$uid] = ['iat' => $iat, 'jwt' => $jwt];
}
ksort($map);
$out = [];
foreach ($map as $uid => $v) $out[$uid] = $v['jwt'];
echo json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
