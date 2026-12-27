<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「我的联盟」路由 fragment（S2）
// ----------------------------------------------------------------------
// 载入顺序同 v6：glob 升序 ⇒ 'm6-profit-alliance.fragment.php' < 'm6.php'
// 权限码：profit.view（商户端 CATALOG 既有码）
// mer_id 只取会话，前端传参忽略；退盟仅店主（服务层再校验一次）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {

    Route::get('profit/alliance', [app\controller\m6\ProfitAlliance::class, 'mine'])
        ->option(['_auth' => true, '_perm' => 'profit.view']);
    // 2026-12-27 分润两线（Task 8）：退盟属旧联盟规则写操作 → 下线（HTTP 410 + code=RULE_RETIRED）。
    // 读接口（我的联盟）保留。
    Route::post('profit/alliance/leave', function () {
        return \app\common\services\v6\V6RuleRetired::resp('merchant');
    })
        ->option(['_auth' => true, '_perm' => 'profit.view']);

})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
