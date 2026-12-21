<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情采集后台路由（D-486）
// | 前缀：/sys/meishida/market
// +----------------------------------------------------------------------

use think\facade\Route;
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;

Route::group(function () {

    Route::group('meishida/market', function () {

        Route::get('cates', '/cates')->name('msdMarketCates')->option([
            '_alias' => '行情品类',
            '_form' => 'meishida/market/cates',
        ]);
        Route::get('summary', '/summary')->name('msdMarketSummary')->option([
            '_alias' => '行情采集概览',
            '_form' => 'meishida/market/summary',
        ]);

        Route::get('specs', '/specs')->name('msdMarketSpecs')->option([
            '_alias' => '行情规格列表',
            '_form' => 'meishida/market/specs',
        ]);
        Route::post('spec/save', '/specSave')->name('msdMarketSpecSave')->option([
            '_alias' => '行情规格保存',
            '_form' => 'meishida/market/spec/save',
        ]);
        Route::delete('spec/:id', '/specDelete')->name('msdMarketSpecDelete')->option([
            '_alias' => '行情规格删除',
            '_form' => 'meishida/market/spec',
        ]);

        Route::get('price/lst', '/priceLst')->name('msdMarketPriceLst')->option([
            '_alias' => '行情价格列表',
            '_form' => 'meishida/market/price/lst',
        ]);
        Route::post('price/save', '/priceSave')->name('msdMarketPriceSave')->option([
            '_alias' => '行情价格保存',
            '_form' => 'meishida/market/price/save',
        ]);
        Route::post('price/import', '/priceImport')->name('msdMarketPriceImport')->option([
            '_alias' => '行情价格导入',
            '_form' => 'meishida/market/price/import',
        ]);
        Route::delete('price/:id', '/priceDelete')->name('msdMarketPriceDelete')->option([
            '_alias' => '行情价格删除',
            '_form' => 'meishida/market/price',
        ]);

    })->prefix('admin.meishida.MarketPrice');

})
    ->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
