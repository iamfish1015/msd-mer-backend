<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端 BFF 路由 · 分润「对外合作线」（/m6/api/profit/external/*）
// |
// | 文件：route/a2ProfitExternalM6.php
// | 为什么叫 a2 开头：同 route/a1ProfitExternalV6.php（glob 字母序 + route/m6.php 组尾 miss 兜底）。
// |
// | 权限码：
// |   查看  profit.view
// |   写    profit.line.edit（红线：只有店主有；员工只读，服务端 fail-closed）
// | 红线：mer_id 一律取 token，不接受前端传 mer_id（防跨店）。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6MerchantAuthMiddleware;
use think\facade\Route;

Route::group('m6/api', function () {
    // 我的对外合作（列表 + 汇总 + 区间配置 + 两条线对照）
    Route::get('profit/external/list', 'm6.ProfitExternal/lst')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '我的对外合作',
    ]);

    // 搜外部职人（候选）
    Route::get('profit/external/candidates', 'm6.ProfitExternal/candidates')->option([
        '_auth' => true,
        '_perm' => 'profit.view',
        '_alias' => '搜外部职人',
    ]);

    // 发起合作（选职人 + 设比例 + 上传协议）
    Route::post('profit/external/create', 'm6.ProfitExternal/create')->option([
        '_auth' => true,
        '_perm' => 'profit.line.edit',
        '_alias' => '发起对外合作',
    ]);

    // 停用 / 启用
    Route::post('profit/external/status', 'm6.ProfitExternal/status')->option([
        '_auth' => true,
        '_perm' => 'profit.line.edit',
        '_alias' => '停用/启用对外合作',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'merchant')
    ->middleware(V6MerchantAuthMiddleware::class);
