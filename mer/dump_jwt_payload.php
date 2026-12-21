<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);

$keys = $redis->keys('merchant_user_*');
echo "COUNT=" . count($keys) . "\n\n";
$shown = 0;
foreach ($keys as $k) {
    $jwt = substr($k, strlen('merchant_user_'));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) continue;
    $b = strtr($parts[1], '-_', '+/');
    $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
    $raw = base64_decode($b);
    echo "RAW_PAYLOAD=" . $raw . "\n";
    $p = json_decode($raw, true);
    echo "PARSED=" . json_encode($p, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (++$shown >= 3) break;
}
