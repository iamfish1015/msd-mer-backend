<?php
$env = parse_ini_file('/var/www/.env', true);
$r = $env['REDIS'] ?? [];
$redis = new Redis();
$redis->connect($r['REDIS_HOSTNAME'], (int)$r['PORT'], 2);
$redis->auth($r['REDIS_PASSWORD']);
$redis->select((int)$r['SELECT']);

$found = null;
foreach ($redis->keys('merchant_user_*') as $k) {
    $jwt = substr($k, strlen('merchant_user_'));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) continue;
    $b = strtr($parts[1], '-_', '+/');
    $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
    $p = json_decode(base64_decode($b), true);
    if (!$p) continue;
    $jid = $p['jid'] ?? null;
    if (is_array($jid) && isset($jid[0]) && (int)$jid[0] === 2) {
        if (!$found || ($p['iat'] ?? 0) > ($found['iat'] ?? 0)) {
            $found = ['jwt' => $jwt, 'iat' => $p['iat'] ?? 0, 'exp' => $p['exp'] ?? 0];
        }
    }
}

if (!$found) { echo "NO_TOKEN_FOR_UID2\n"; exit(1); }
echo "SELECTED_TOKEN iat=" . date('Y-m-d H:i:s', $found['iat']) . " exp=" . date('Y-m-d H:i:s', $found['exp']) . "\n\n";

$base = 'https://mer.simadongpin.com';
$paths = ['/api/meishida/merchant/vip', '/api/user'];

foreach ($paths as $p) {
    $ch = curl_init($base . $p);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Token: ' . $found['jwt'], 'Accept: application/json'],
        CURLOPT_TIMEOUT => 15,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    echo "{$p} => HTTP {$code}\n  " . substr((string)$res, 0, 300) . "\n\n";
}
