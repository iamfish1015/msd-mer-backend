<?php
// 生成后台管理员 API Token（仅用于验收，不改账号密码）
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/vendor/autoload.php';
$app = new \think\App('/var/www/');
$app->initialize();
try {
    $admin = \app\common\model\system\admin\Admin::find(1);
    if (!$admin) { echo "NO_ADMIN\n"; exit(1); }
    $svc = app()->make(\crmeb\services\security\CoreAuthTokenService::class);
    $t = $svc->createAdminToken($admin);
    echo "ADMIN_TOKEN=" . (is_array($t) ? ($t['token'] ?? json_encode($t)) : (string)$t) . "\n";
    echo "RAW=" . json_encode($t) . "\n";
} catch (\Throwable $e) {
    echo "ERR: " . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n";
}
