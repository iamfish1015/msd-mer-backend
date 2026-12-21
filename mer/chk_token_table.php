<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4",
    $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "=== token 相关表 ===\n";
foreach ($pdo->query("SHOW TABLES LIKE '%token%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $c = $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    echo "{$t}: {$c} 行\n";
}

echo "\n=== 用户 token 表结构/最近记录 ===\n";
$tables = $pdo->query("SHOW TABLES LIKE '%user_token%'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    $cols = $pdo->query("SHOW COLUMNS FROM `{$t}`")->fetchAll(PDO::FETCH_COLUMN);
    echo "{$t} cols=" . implode(',', $cols) . "\n";
    $rows = $pdo->query("SELECT * FROM `{$t}` ORDER BY 1 DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $o = [];
        foreach ($r as $k => $v) { if (in_array($k, ['id','user_id','token','type','expire_time','create_time','update_time','token_type'])) $o[$k] = is_string($v) && strlen($v) > 20 ? substr($v,0,16).'...' : $v; }
        echo "  " . json_encode($o, JSON_UNESCAPED_UNICODE) . "\n";
    }
}
