<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打单机与打印 - 商户端路由（自动加载：route/merchant/*.php）
// | OWNER: b2-print
// | 前缀：/mer/meishida/print/*
// | 鉴权：MerchantTokenMiddleware（merId 只从 token 取）+ MerchantAuthMiddleware
// |   1 GET  device/lst      我的打印机（只读）
// |   2 GET  task/lst        我的打单任务与留痕
// |   3 POST task/:id/print  补打/重投（第 4 次需 print.reprint_override）
// |   另：GET template/preview 单据预览（限本店单据）
// | 判权在控制器内走 MerchantPermService（唯一判权入口），因此这里不加 _perm，
// | 避免权限码目录未同步时把整组商户接口误伤成 403。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;
use app\controller\merchant\meishida\PrintController;

Route::group(function () {
    Route::group('meishida/print', function () {
        Route::get('device/lst', [PrintController::class, 'deviceLst'])
            ->option(['_alias' => '我的打印机（只读）', '_auth' => true]);
        Route::get('task/lst', [PrintController::class, 'taskLst'])
            ->option(['_alias' => '我的打印任务与留痕', '_auth' => true]);
        Route::get('template/preview', [PrintController::class, 'preview'])
            ->option(['_alias' => '单据模板预览（商户）', '_auth' => true]);
        Route::post('task/:id/print', [PrintController::class, 'taskPrint'])
            ->option(['_alias' => '补打/重投', '_auth' => true]);
    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
