<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序 API 路由 · 分润「对外合作线」（职人端）· 2026-12-27 fix wave 1（W1-H）
// | 前缀：/api/meishida/profit/external
// | 说明：route/api.php 自动 include 本目录全部文件；UserTokenMiddleware 显式挂载
// | 2026-12-27：对外合作线整条下线（职人端「我的对外合作」读接口 index/detail → 410 RULE_RETIRED）。
// +----------------------------------------------------------------------
use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;

Route::group('meishida/profit/external', function () {
    Route::get('', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
    Route::get('detail', function () { return \app\common\services\v6\V6RuleRetired::resp('merchant'); });
})->middleware(UserTokenMiddleware::class);
