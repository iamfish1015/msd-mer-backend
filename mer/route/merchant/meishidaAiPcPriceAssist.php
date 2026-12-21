<?php
// +----------------------------------------------------------------------
// | 每食达 · PC 商品价格设置 AI 填价助手（1.0.269）路由（新增独立文件；不改共享 route/merchant/*）
// | 前缀：/mer/meishida/ai/*（route/merchant.php 自动 scandir include 本目录全部文件）
// | 鉴权：MerchantTokenMiddleware（X-Token=PC 商户 token；未登录=既有「请登录」）
// |       + MerchantAuthMiddleware（_auth=false：不新增菜单/权限节点；不改 eb_system_menu/eb_relevance）
// | 说明：
// |   - GET  /mer/meishida/ai/pc-price-assist/config   开关/口径/限额/预算
// |   - POST /mer/meishida/ai/pc-price-assist          站内同品类参考区间 + AI/模板说明
// |   - 只返回参考/说明，不重算价、不写商品/价格/审核/业务表；开关默认关（msd_ai_pc_price_assist_enabled）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/ai', function () {
        Route::get('pc-price-assist/config', [app\controller\merchant\meishida\AiPcPriceAssist::class, 'config'])
            ->option(['_alias' => 'PC AI 填价助手配置', '_auth' => false]);
        Route::post('pc-price-assist', [app\controller\merchant\meishida\AiPcPriceAssist::class, 'assist'])
            ->option(['_alias' => 'PC AI 填价助手测算', '_auth' => false]);
    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
