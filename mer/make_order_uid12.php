<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$srcOrderId = 14;
$targetUid  = 12;
$now = date('Y-m-d H:i:s');
$sn  = 'wxo' . (int)(microtime(true) * 1000) . mt_rand(10000, 99999);

$pdo->beginTransaction();
try {
    // 1) 组单
    $g = $pdo->query("SELECT * FROM eb_store_group_order WHERE group_order_id=14")->fetch(PDO::FETCH_ASSOC);
    if (!$g) throw new Exception('源组单不存在');
    unset($g['group_order_id']);
    $g['group_order_sn'] = $sn;
    $g['uid'] = $targetUid;
    $g['paid'] = 0;
    $g['msd_trade_stage'] = 0;
    $g['create_time'] = $now;
    if (isset($g['update_time'])) $g['update_time'] = $now;
    $cols = array_keys($g);
    $sql = "INSERT INTO eb_store_group_order (`" . implode('`,`', $cols) . "`) VALUES (" .
           implode(',', array_fill(0, count($cols), '?')) . ")";
    $pdo->prepare($sql)->execute(array_values($g));
    $newGroupId = (int)$pdo->lastInsertId();

    // 2) 子单
    $o = $pdo->query("SELECT * FROM eb_store_order WHERE order_id={$srcOrderId}")->fetch(PDO::FETCH_ASSOC);
    if (!$o) throw new Exception('源子单不存在');
    $oldOrderId = (int)$o['order_id'];
    unset($o['order_id']);
    $o['group_order_id'] = $newGroupId;
    $o['order_sn'] = $sn;
    $o['uid'] = $targetUid;
    $o['paid'] = 0;
    $o['status'] = 0;
    $o['is_del'] = 0;
    if (isset($o['is_system_del'])) $o['is_system_del'] = 0;
    $o['msd_trade_stage'] = 0;
    $o['msd_quoted'] = 1;
    $o['create_time'] = $now;
    if (isset($o['update_time'])) $o['update_time'] = $now;
    if (isset($o['pay_time'])) $o['pay_time'] = null;
    $cols = array_keys($o);
    $sql = "INSERT INTO eb_store_order (`" . implode('`,`', $cols) . "`) VALUES (" .
           implode(',', array_fill(0, count($cols), '?')) . ")";
    $pdo->prepare($sql)->execute(array_values($o));
    $newOrderId = (int)$pdo->lastInsertId();

    // 3) 订单商品
    $items = $pdo->query("SELECT * FROM eb_store_order_product WHERE order_id={$oldOrderId}")->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) throw new Exception('源订单无商品');
    foreach ($items as $it) {
        unset($it['order_product_id']);
        $it['order_id'] = $newOrderId;
        $cols = array_keys($it);
        $sql = "INSERT INTO eb_store_order_product (`" . implode('`,`', $cols) . "`) VALUES (" .
               implode(',', array_fill(0, count($cols), '?')) . ")";
        $pdo->prepare($sql)->execute(array_values($it));
    }

    $pdo->commit();
    echo "OK newGroupId={$newGroupId} newOrderId={$newOrderId} sn={$sn} uid={$targetUid}\n";
} catch (\Throwable $e) {
    $pdo->rollBack();
    echo "FAILED: " . $e->getMessage() . "\n";
}

echo "\n=== uid=12 订单 ===\n";
foreach ($pdo->query("SELECT order_id,group_order_id,order_sn,uid,pay_price,paid,is_del,msd_trade_stage,msd_quoted FROM eb_store_order WHERE uid=12 ORDER BY order_id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
