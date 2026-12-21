<?php
// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;
use app\common\middleware\AllowOriginMiddleware;

Route::group('pc', function () {
    Route::group(function () {
        Route::get('config', [app\controller\pc\Common::class, 'config']);
        Route::get('home', [app\controller\pc\Common::class, 'home']);
        Route::get('hot_banner/:type', [app\controller\pc\Common::class, 'hotBanner']);
        Route::get('mer_config/:mer_id', [app\controller\pc\Common::class, 'mer_config']);
        Route::get('login/scan', [app\controller\pc\Auth::class, 'scanLogin']);
        Route::post('login/scan/check', [app\controller\pc\Auth::class, 'checkScanLogin']);
        Route::get('mer_category', [app\controller\pc\store\MerchantCategory::class, 'lst']);
    });
    Route::group(function () {
        Route::get('rec_list', [app\controller\pc\Common::class, 'homeRecommend']);
        Route::get('care', [app\controller\pc\store\Merchant::class, 'Care']);
    })->middleware(UserTokenMiddleware::class, false);

})->middleware(AllowOriginMiddleware::class);
