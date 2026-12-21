<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码绑定路由（买家端 / 小程序）
// | 说明：route/api.php 自动 include 本目录全部文件
// |   GET  meishida/shop/landing   扫码落地页（允许游客，登录后带买家状态）
// |   POST meishida/shop/bind      扫码绑定（需登录）
// |   GET  meishida/shop/mine      我的绑定状态（需登录）
// |   GET  meishida/merchant/shop-code            商户小程序端：我的店铺码
// |   POST meishida/merchant/shop-code/regenerate 商户小程序端：重新生成
// |   GET  meishida/merchant/shop-bind/buyers     商户小程序端：已绑定买家
// | 注：全部用静态路径（不用空路径 group），满足 route_complete_match 静态优先
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

// 扫码落地：游客可看商户名与绑定说明；带 token 时追加买家认证/绑定状态
Route::get('meishida/shop/landing', [app\controller\api\meishida\ShopBindController::class, 'landing'])
    ->middleware(UserTokenMiddleware::class, false);

Route::post('meishida/shop/bind', [app\controller\api\meishida\ShopBindController::class, 'bind'])
    ->middleware(UserTokenMiddleware::class);

Route::get('meishida/shop/mine', [app\controller\api\meishida\ShopBindController::class, 'mine'])
    ->middleware(UserTokenMiddleware::class);

// 商户端（小程序）：店铺码 + 已绑定买家
Route::get('meishida/merchant/shop-code', [app\controller\api\meishida\MerchantShopCodeController::class, 'code'])
    ->middleware(UserTokenMiddleware::class);

Route::post('meishida/merchant/shop-code/regenerate', [app\controller\api\meishida\MerchantShopCodeController::class, 'regenerate'])
    ->middleware(UserTokenMiddleware::class);

Route::get('meishida/merchant/shop-bind/buyers', [app\controller\api\meishida\MerchantShopCodeController::class, 'buyers'])
    ->middleware(UserTokenMiddleware::class);
