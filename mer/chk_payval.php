<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO(
    "mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'],
    $db['PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$keys = ['pay_routine_mchid','pay_routine_public_id','pay_routine_type','pay_routine_serial_no_v3','pay_routine_client_cert','pay_routine_client_key','pay_weixin_mchid','pay_weixin_public_id','pay_weixin_type','pay_weixin_serial_no_v3','msd_pay_test_pids'];
foreach ($keys as $k) {
    $v = (string)$pdo->query("SELECT value FROM eb_system_config_value WHERE config_key='{$k}'")->fetchColumn();
    echo $k . ' = [' . $v . ']' . PHP_EOL;
}
