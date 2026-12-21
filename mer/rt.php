<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);
$keys = $redis->keys('*');
$prefixes = [];
foreach ($keys as $k) {
    $p = preg_replace('/[0-9a-zA-Z_\-\.]{20,}$/', '*', $k);
    $prefixes[$p] = ($prefixes[$p] ?? 0) + 1;
}
arsort($prefixes);
echo "=== KEY PREFIXES ===\n";
foreach (array_slice($prefixes, 0, 40, true) as $p => $c) echo "$c  $p\n";
echo "\n=== USER TOKEN SAMPLE ===\n";
$i=0;
foreach ($keys as $k) {
    if (strpos($k, 'merchant_user_') !== 0) continue;
    $jwt = substr($k, strlen('merchant_user_'));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) continue;
    $b = strtr($parts[1], '-_', '+/'); $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
    $p = json_decode(base64_decode($b), true);
    echo "KEY=" . substr($k,0,40) . "... PAYLOAD=" . json_encode($p) . " TTL=" . $redis->ttl($k) . "\n";
    if (++$i >= 3) break;
}
echo "\n=== COUNT merchant_user_* ===\n";
echo count($redis->keys('merchant_user_*')) . "\n";
