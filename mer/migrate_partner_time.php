<?php
date_default_timezone_set('Asia/Shanghai');
$env = parse_ini_file('/var/www/.env', true);
$d = $env['DATABASE'];
$pdo = new PDO("mysql:host={$d['HOSTNAME']};port={$d['HOSTPORT']};dbname={$d['DATABASE']};charset=utf8mb4",
    $d['USERNAME'], $d['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$cols = $pdo->query("SHOW COLUMNS FROM eb_meishida_region_partner")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('start_time', $cols)) {
    $pdo->exec("ALTER TABLE eb_meishida_region_partner ADD COLUMN start_time datetime NULL COMMENT '合作开始时间' AFTER rate");
    echo "ADDED start_time\n";
} else {
    echo "start_time 已存在\n";
}

if (!in_array('end_time', $cols)) {
    $pdo->exec("ALTER TABLE eb_meishida_region_partner ADD COLUMN end_time datetime NULL COMMENT '合作结束时间，NULL=长期' AFTER start_time");
    echo "ADDED end_time\n";
} else {
    echo "end_time 已存在\n";
}

// 现有合伙人补默认期限：开始=创建时间，结束=开始+1年
$pdo->exec("UPDATE eb_meishida_region_partner SET start_time = COALESCE(create_time, '2026-12-01 00:00:00') WHERE start_time IS NULL");
$pdo->exec("UPDATE eb_meishida_region_partner SET end_time = DATE_ADD(start_time, INTERVAL 1 YEAR) WHERE end_time IS NULL AND start_time IS NOT NULL");

echo "\n=== 迁移后 ===\n";
foreach ($pdo->query("SELECT partner_id, uid, level, region_name, rate, status, start_time, end_time FROM eb_meishida_region_partner ORDER BY partner_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
