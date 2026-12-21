<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · AI 余额/用量路由（独立文件，**不改 route/v6.php**）
// +----------------------------------------------------------------------
// | 载入方式：ThinkPHP `Http::loadRoutes()` 对 route 目录做 glob(*.php) 全量 include，
// |           任何新增 route/*.php 都会被自动加载（已在生产 vendor 源码核对：
// |           vendor/topthink/framework/src/think/Http.php:226 loadRoutes → glob($routePath.'*.php')）。
// |           因此本文件只新增路由，不修改任何既有路由文件，回滚=删文件。
// | 前缀：/v6/api（平台端 BFF 新前缀；与旧 /sys 完全并行）
// | 鉴权：V6PlatformAuthMiddleware（平台 token + 权限码 fail-closed）
// | 权限码：sys.config.view（看系统配置只读 —— 与「看额度/成本」语义最贴近，且无需新增码表）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    // 余额摘要：可用额度 / 币种 / 检查时间 / 档位 / 阈值 / 今日消耗 / 日预算
    Route::get('ai/balance', 'v6.AiBalance/index')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
    ]);

    // 最近 N 次检查记录（默认 20，最大 100；前端下钻列表）
    Route::get('ai/balance/history', 'v6.AiBalance/history')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
    ]);

    // 按场景消耗聚合（range=today|7d）
    Route::get('ai/usage', 'v6.AiBalance/usage')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
