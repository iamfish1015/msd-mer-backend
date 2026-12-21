<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$host = $r['HOSTNAME'] ?? '127.0.0.1';
$port = (int)($r['PORT'] ?? $r['HOSTPORT'] ?? 6379);
$pass = $r['PASSWORD'] ?? '';
$db   = (int)($r['SELECT'] ?? 0);

echo "REDIS host={$host} port={$port} db={$db} hasPass=" . ($pass ? 'Y' : 'N') . "\n";

try {
    $redis = new Redis();
    $ok = $redis->connect($host, $port, 2);
    if ($pass !== '') $redis->auth($pass);
    $redis->select($db);
    echo "PING=" . $redis->ping() . "\n";
    echo "DBSIZE=" . $redis->dbSize() . "\n";
    $keys = $redis->keys('*token*');
    echo "TOKEN_KEYS=" . count($keys) . "\n";
    foreach (array_slice($keys, 0, 8) as $k) {
        $ttl = $redis->ttl($k);
        echo "  {$k} (ttl={$ttl})\n";
    }
} catch (\Throwable $e) {
    echo "REDIS_ERR: " . $e->getMessage() . "\n";
}

echo "\n=== 小程序 appsecret ===\n";
$pdo = new PDO("mysql:host={$env['DATABASE']['HOSTNAME']};port={$env['DATABASE']['HOSTPORT']};dbname={$env['DATABASE']['DATABASE']};charset=utf8mb4",
    $env['DATABASE']['USERNAME'], $env['DATABASE']['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rows = $pdo->query("SELECT config_key, LEFT(value, 8) AS head, LENGTH(value) AS len FROM eb_system_config_value WHERE config_key IN ('routine_appId','routine_appsecret')")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $row) echo "  {$row['config_key']} = {$row['head']}... (len={$row['len']})\n";
