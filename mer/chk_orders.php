<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO(
    "mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'],
    $db['PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
echo "=== 最近10笔订单 ===\n";
$rows = $pdo->query("SELECT order_id,group_order_id,order_sn,uid,mer_id,total_num,pay_price,paid,pay_time,status,msd_trade_stage,msd_quoted,create_time FROM eb_store_order WHERE is_del=0 ORDER BY order_id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    echo "order_id={$r['order_id']} grp={$r['group_order_id']} sn={$r['order_sn']} uid={$r['uid']} mer={$r['mer_id']} num={$r['total_num']} price={$r['pay_price']} paid={$r['paid']} pay_time=[{$r['pay_time']}] stage={$r['msd_trade_stage']} quoted={$r['msd_quoted']} ct={$r['create_time']}\n";
}
echo "\n=== 是否存在已支付订单（验证支付链路曾走通）===\n";
$c = $pdo->query("SELECT COUNT(*) FROM eb_store_order WHERE paid=1 AND is_del=0")->fetchColumn();
echo "paid_orders=$c\n";
$p = $pdo->query("SELECT order_id,order_sn,pay_price,pay_time FROM eb_store_order WHERE paid=1 AND is_del=0 ORDER BY order_id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
foreach ($p as $r) echo "  PAID order_id={$r['order_id']} sn={$r['order_sn']} price={$r['pay_price']} pay_time={$r['pay_time']}\n";
