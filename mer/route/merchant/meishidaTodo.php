<?php
// +----------------------------------------------------------------------
// | V5.15 · 商户待办路由（演练修正版 v2：补 MerchantAuthMiddleware）
// | 路径：GET /mer/meishida/todo/summary（新路径，无冲突）
// | 修正点：交付包仅写了路由、未挂鉴权链；与其它 /mer 路由一致补齐
// |   MerchantToken + MerchantAuth + AllowOrigin + Log（店主 level=0 天然放行）。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/todo', function () {
        Route::get('summary', [\app\controller\merchant\meishida\Todo::class, 'summary'])
            ->name('merchantMeishidaTodoSummary')
            ->option(['_alias' => '商户待办汇总', '_auth' => true, '_form' => 'meishida/todo/summary']);
    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
