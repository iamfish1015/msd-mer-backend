<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);

$keys = $redis->keys('*');
echo "TOTAL=" . count($keys) . "\n";
$prefix = [];
foreach ($keys as $k) {
    $p = preg_replace('/[0-9a-f]{8,}/i', '{hash}', $k);
    $p = preg_replace('/\d+/', '{n}', $p);
    $prefix[$p] = ($prefix[$p] ?? 0) + 1;
}
arsort($prefix);
$i = 0;
foreach ($prefix as $p => $c) {
    echo "  {$p}  x{$c}\n";
    if (++$i >= 25) break;
}
