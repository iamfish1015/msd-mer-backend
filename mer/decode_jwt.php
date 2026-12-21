<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);

echo "NOW=" . time() . " (" . date('Y-m-d H:i:s') . ")\n\n";

$keys = $redis->keys('merchant_user_*');
echo "USER_TOKEN_KEYS=" . count($keys) . "\n";
foreach ($keys as $k) {
    $jwt = substr($k, strlen('merchant_user_'));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) continue;
    $b = strtr($parts[1], '-_', '+/');
    $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
    $p = json_decode(base64_decode($b), true);
    if (!$p) continue;
    $exp = $p['exp'] ?? 0;
    $nbf = $p['nbf'] ?? 0;
    $iat = $p['iat'] ?? 0;
    $jid = $p['jid'] ?? [];
    echo "uid=" . (is_array($jid) ? implode('/', $jid) : $jid)
       . " iat={$iat}(" . date('Y-m-d H:i', $iat) . ")"
       . " nbf={$nbf}"
       . " exp={$exp}(" . date('Y-m-d H:i', $exp) . ")"
       . " expired=" . ($exp < time() ? 'YES' : 'NO') . "\n";
}

echo "\n=== JWT 配置 ===\n";
$jwtCfg = '/var/www/config/jwt.php';
if (is_file($jwtCfg)) {
    foreach (file($jwtCfg) as $line) {
        if (preg_match('/expire|ttl|leeway|secret/i', $line)) echo trim($line) . "\n";
    }
} else {
    echo "config/jwt.php 不存在\n";
}
