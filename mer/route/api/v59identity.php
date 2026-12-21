<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户身份打通 —— 小程序侧「扫码确认登录」路由
// +----------------------------------------------------------------------
// | 说明：route/api.php 会自动 include 本目录全部文件，无需改 meishida.php。
// |       身份靠 join token（小程序登录态换取，x-join-token 头），控制器内自行校验；
// |       这里不挂 UserTokenMiddleware（那是 C 端购物身份，与商户身份不是一回事）。
// |
// | 前端（小程序）改动属另一条线：本包只交付后端契约与联调说明。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\controller\api\meishida\MerchantQrController;
use think\facade\Route;

Route::group('meishida/merchant-qr', function () {

    // 候选店（确认页展示店名 + 角色，防"帮我扫个码"钓鱼）
    Route::get('shops', [MerchantQrController::class, 'shops'])->name('msdMerchantQrShops');

    // 确认登录（把当前小程序身份的 uid 绑到 PC 的 challenge 上）
    Route::post('confirm', [MerchantQrController::class, 'confirm'])->name('msdMerchantQrConfirm');

})->middleware(AllowOriginMiddleware::class)->option([
    '_auth' => false,
]);
