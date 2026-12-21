<?php
// +----------------------------------------------------------------------
// | 每食达：G10 大促活动 / 满减档位平台配置路由（D-536）
// | 前缀：/sys/meishida/promotion
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/promotion', function () {
        Route::get('lst', '/lst')->option(['_alias' => '大促活动列表', '_auth' => true, '_form' => 'meishida/promotion/lst']);
        Route::post('save', '/save')->option(['_alias' => '大促活动保存', '_auth' => true, '_form' => 'meishida/promotion/save']);
        Route::post('toggle', '/toggle')->option(['_alias' => '大促活动上下线', '_auth' => true, '_form' => 'meishida/promotion/toggle']);
        Route::get('discount/lst', '/discountLst')->option(['_alias' => '满减档位列表', '_auth' => true, '_form' => 'meishida/promotion/discount/lst']);
        Route::post('discount/save', '/discountSave')->option(['_alias' => '满减档位保存', '_auth' => true, '_form' => 'meishida/promotion/discount/save']);
        Route::post('discount/review', '/discountReview')->option(['_alias' => '满减档位审批', '_auth' => true, '_form' => 'meishida/promotion/discount/review']);
        Route::post('discount/toggle', '/discountToggle')->option(['_alias' => '满减档位上下线', '_auth' => true, '_form' => 'meishida/promotion/discount/toggle']);
    })->prefix('admin.meishida.Promotion');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
