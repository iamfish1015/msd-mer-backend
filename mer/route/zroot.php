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

use app\common\middleware\CheckSiteOpenMiddleware;
use app\common\middleware\InstallMiddleware;
use think\facade\Route;

// 客服入口
Route::group(config('admin.service_prefix'), function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'kefu.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 行情采集台（D-486，独立静态页，复用后台管理员登录）
Route::group('market-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'market-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 拿样配置台（D-510，独立静态页，复用后台管理员登录）
Route::group('sample-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'sample-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 广告位（D-546，独立静态页，复用后台管理员登录）
Route::group('ad-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'ad-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 客服工作台（D-547，独立静态页，复用后台管理员登录）
Route::group('kefu-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'kefu-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 商家工作台（D-548，独立静态页，商家账号登录）
Route::group('mer-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'mer-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 商户分组（D-545，独立静态页，复用后台管理员登录）
Route::group('merchant-group-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'merchant-group-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 经营报表（D-544，独立静态页，复用后台管理员登录）
Route::group('report-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'report-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 统一审核台（D-543，独立静态页，复用后台管理员登录）
Route::group('review-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'review-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 区域合伙人管理（D-788，独立静态页，复用后台管理员登录）
Route::group('region-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'region-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 行情周报配置台（D-792，独立静态页，复用后台管理员登录）
Route::group('weekly-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'weekly-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 佣金看板（D-519，独立静态页，复用后台管理员登录）
Route::group('brokerage-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'brokerage-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 开屏/弹窗/专题配置台（D-524，独立静态页，复用后台管理员登录）
Route::group('promo-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'promo-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 限购配置台（D-532，独立静态页，复用后台管理员登录）
Route::group('limit-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'limit-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 大促 / 满减配置台（D-536，独立静态页，复用后台管理员登录）
Route::group('promotion-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'promotion-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 商户入口
Route::group(config('admin.merchant_prefix'), function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'mer.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

// 平台入口
// 推广风控台（D-578，独立静态页，复用后台管理员登录）
Route::group('promoter-admin', function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'promoter-admin' . $DB . 'index.html');
    });
})->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

Route::group(config('admin.admin_prefix'), function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'system.html');
    });
})->middleware(InstallMiddleware::class);

// 代理入口
Route::group(config('admin.agent_prefix'), function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'system.html');
    });
})->middleware(InstallMiddleware::class);

// 商户入口
Route::group(config('admin.circle_prefix'), function () {
    Route::miss(function () {
        $DB = DIRECTORY_SEPARATOR;
        return __view(app()->getRootPath() . 'public' . $DB . 'system.html');
    });
})->middleware(InstallMiddleware::class);

Route::group(function(){
    $DS = DIRECTORY_SEPARATOR;
    if (is_dir(app()->getRootPath() . 'public' . $DS . 'pc')) {
        Route::any('/', 'pc.View/pc');
    } else {
        Route::any('/', 'View/h5');
    }

    Route::group('pages', function () {
        Route::miss('View/h5');
    });

    Route::group('open-location', function () {
        Route::miss('View/h5');
    });

    Route::miss(function(){
        $DS = DIRECTORY_SEPARATOR;
        if (is_dir(app()->getRootPath() . 'public' . $DS . 'pc')) {
            if (file_exists(app()->getRootPath() . 'public' . $DS . 'pc'. $DS . 'index.html')) {
                return app()->make(\app\controller\pc\View::class)->pc();
            }
        }
        return  app()->make(\app\controller\View::class)->h5();
    });
})
    ->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class);

