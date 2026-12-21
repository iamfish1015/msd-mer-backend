<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「AI 自动回复」控制台路由（/v6/api/kefu/ai/autoreply/*）
// +----------------------------------------------------------------------
// | 文件：route/a3KefuAutoReplyV6.php
// | 为什么 a3 开头：route/*.php 按文件名字母序载入，route/v6.php 组内结尾有 Route::miss() 兜底；
// |   本文件必须排在 v6.php 之前，否则新接口永远 404（与 a0KefuAiV6.php 同一处理）。
// |
// | 权限：读 kefu.view / 写 kefu.reply（既有码，不新增）；Kill Switch 与平台总闸在控制器内再判超管。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    // 状态：平台总闸 / Kill Switch / 今日费用 / 24h 尝试统计 / 8 类白名单
    Route::get('kefu/ai/autoreply/state', 'v6.KefuAutoReply/state')->option([
        '_auth' => true,
        '_perm' => 'kefu.view',
        '_alias' => 'AI 自动回复状态',
    ]);

    // 单商户开关/熔断列表
    Route::get('kefu/ai/autoreply/merchants', 'v6.KefuAutoReply/merchants')->option([
        '_auth' => true,
        '_perm' => 'kefu.view',
        '_alias' => 'AI 自动回复商户列表',
    ]);

    // 平台总闸 / Kill Switch（仅超管）/ 单商户开关
    Route::post('kefu/ai/autoreply/switch', 'v6.KefuAutoReply/switch')->option([
        '_auth' => true,
        '_perm' => 'kefu.reply',
        '_alias' => 'AI 自动回复开关',
    ]);

    // 运营标记「这条 AI 回复被投诉」（与买家端投诉同一落库链路）
    Route::post('kefu/ai/autoreply/complaint', 'v6.KefuAutoReply/complaint')->option([
        '_auth' => true,
        '_perm' => 'kefu.reply',
        '_alias' => 'AI 自动回复投诉',
    ]);

    // 平台解除单商户熔断
    Route::post('kefu/ai/autoreply/reset-circuit', 'v6.KefuAutoReply/resetCircuit')->option([
        '_auth' => true,
        '_perm' => 'kefu.reply',
        '_alias' => '解除 AI 自动回复熔断',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
