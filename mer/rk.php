<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);
$keys = $redis->keys('*');
echo "TOTAL=" . count($keys) . "\n";
$groups = [];
foreach ($keys as $k) {
    if (preg_match('/^merchant_user_/', $k)) { $g = 'merchant_user_*'; }
    elseif (preg_match('/^([a-zA-Z0-9_]+?)_[A-Za-z0-9_\-]{10,}$/', $k, $m)) { $g = $m[1] . '_*'; }
    else { $g = preg_replace('/\d+/', 'N', $k); }
    $groups[$g] = ($groups[$g] ?? 0) + 1;
}
arsort($groups);
foreach (array_slice($groups, 0, 50, true) as $g => $c) echo "$c\t$g\n";
echo "\n=== keys containing admin/sys ===\n";
foreach ($keys as $k) { if (preg_match('/admin|sys|manage/i', $k)) echo substr($k,0,120) . "\n"; }
