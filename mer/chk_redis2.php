<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? $env['redis'] ?? [];
$host = $r['REDIS_HOSTNAME'] ?? $r['HOSTNAME'] ?? '127.0.0.1';
$port = (int)($r['PORT'] ?? 6379);
$pass = $r['REDIS_PASSWORD'] ?? $r['PASSWORD'] ?? '';
$db   = (int)($r['SELECT'] ?? $r['REDIS_DB'] ?? 0);

echo "KEY_NAMES=" . implode(',', array_keys($r)) . "\n";
echo "REDIS host={$host} port={$port} db={$db} hasPass=" . ($pass ? 'Y' : 'N') . "\n";

try {
    $redis = new Redis();
    $redis->connect($host, $port, 2);
    if ($pass !== '') $redis->auth($pass);
    $redis->select($db);
    echo "PING=" . $redis->ping() . "\n";
    echo "DBSIZE=" . $redis->dbSize() . "\n";
    $keys = $redis->keys('*token*');
    echo "TOKEN_KEYS=" . count($keys) . "\n";
    foreach (array_slice($keys, 0, 10) as $k) {
        echo "  {$k} ttl=" . $redis->ttl($k) . "\n";
    }
} catch (\Throwable $e) {
    echo "REDIS_ERR: " . $e->getMessage() . "\n";
}
