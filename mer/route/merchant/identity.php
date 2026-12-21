<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户身份打通 —— PC 后台登录/选店路由（免登录）
// +----------------------------------------------------------------------
// | 说明：route/merchant.php 会自动 include 本目录全部文件，无需改任何既有路由文件。
// |       这 6 条都是"登录前"接口，所以 _auth=false + AllowOrigin；签发的 token 与旧
// |       /mer/login 完全一致（MerchantTokenMiddleware 无感）。
// |
// | 与旧接口的关系：POST /mer/login（account+pwd）**保留不动**，作为最长 6 个月的兼容通道；
// | 本文件是新增的三分法入口，前端登录页切换过去即可。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\controller\merchant\system\admin\MerchantLoginController;
use app\controller\merchant\system\admin\MerchantShopController;
use think\facade\Route;

Route::group(function () {

    // 路径 1：手机号 + 短信验证码（推荐默认；发码复用 /api/meishida/portal/send-code）
    Route::post('login/sms', [MerchantLoginController::class, 'smsLogin'])->name('merchantLoginSms')->option([
        '_alias' => '手机号验证码登录',
        '_auth'  => false,
    ]);

    // 路径 2：手机号 + 密码（eb_user.pwd 优先；旧 merchant_admin.pwd 兼容）
    Route::post('login/pwd', [MerchantLoginController::class, 'pwdLogin'])->name('merchantLoginPwd')->option([
        '_alias' => '手机号密码登录',
        '_auth'  => false,
    ]);

    // 路径 3：微信扫码（PC 出码 / 轮询）
    Route::post('login/qr/create', [MerchantLoginController::class, 'qrCreate'])->name('merchantLoginQrCreate')->option([
        '_alias' => '扫码登录出码',
        '_auth'  => false,
    ]);
    Route::post('login/qr/poll', [MerchantLoginController::class, 'qrPoll'])->name('merchantLoginQrPoll')->option([
        '_alias' => '扫码登录轮询',
        '_auth'  => false,
    ]);

    // 一人多店：选店票 → 候选列表 → 选定换 token
    Route::get('login/shop/list', [MerchantShopController::class, 'shopList'])->name('merchantLoginShopList')->option([
        '_alias' => '选店候选列表',
        '_auth'  => false,
    ]);
    Route::post('login/shop/select', [MerchantShopController::class, 'shopSelect'])->name('merchantLoginShopSelect')->option([
        '_alias' => '选定店铺登录',
        '_auth'  => false,
    ]);

})->middleware(AllowOriginMiddleware::class)->option([
    '_auth' => false,
]);
