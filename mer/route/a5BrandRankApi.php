<?php
// +----------------------------------------------------------------------
// | 每食达 C 端 · 「品牌榜」路由（/api/meishida/brand/rank）
// +----------------------------------------------------------------------
// | 文件：route/a5BrandRankApi.php
// | 为什么 a5 开头：think\Http::loadRoutes() 用 glob('route/*.php') 按**文件名字母序**载入，
// |   route/api.php 组的结尾、route/m6.php、route/v6.php 各组结尾都有 Route::miss() 兜底。
// |   本文件必须排在它们之前载入，否则 /api/meishida/brand/rank 会先命中外层 miss。
// |   （既有路由文件一行未改：route/api.php 与本文件互不干涉，谁先注册谁命中。）
// |
// | 鉴权：公开只读（游客可读，与 /api/meishida/rating/status 同一口径）；不挂 UserTokenMiddleware。
// | 中间件链与 route/api.php 的 api/ 组保持一致（跨域 / 未安装 / 关站 / 请求锁）。
// | 红线：只读；榜单数据来自 eb_meishida_brand_rank 缓存表，不在请求里聚合业务表。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\CheckSiteOpenMiddleware;
use app\common\middleware\InstallMiddleware;
use app\common\middleware\RequestLockMiddleware;
use think\facade\Route;

Route::group('api/meishida', function () {
    // 品牌榜：tab=overall|hot|new（缺省 overall），limit 缺省 20 / 上限 50
    Route::get('brand/rank', [app\controller\api\meishida\BrandRankController::class, 'rank']);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(InstallMiddleware::class)
    ->middleware(CheckSiteOpenMiddleware::class)
    ->middleware(RequestLockMiddleware::class);
