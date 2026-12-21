<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端 BFF 路由 · 客服 AI 助手（/v6/api/kefu/ai/*、/v6/api/kefu/kb/*）
// +----------------------------------------------------------------------
// | 文件：route/a0KefuAiV6.php
// | 为什么 a0 开头：think\Http::loadRoutes() 按**文件名字母序** glob 载入 route/*.php，
// |   而 route/v6.php 组内结尾有 Route::miss()（兜底 404）。若本文件排在 v6.php 之后载入，
// |   请求会先命中外层 miss → 新接口永远 404。用 a0 前缀保证**排在 v6.php 之前**载入。
// |   （既有路由文件一行不改：sql/01 建表 + 本文件落位即可）
// |
// | 权限码（与既有客服接口同一套，不新增码、不做权限迁移）：
// |   读（话术推荐/摘要/话术库列表）  kefu.view
// |   写（话术库新增/编辑/删除）      kefu.reply
// |
// | 红线：本文件**没有**任何「发送消息」路由。AI 只产草稿；发送仍走既有 POST /v6/api/kefu/reply，
// |       由运营在页面上确认后触发 —— 接口层面就不可能「AI 自动回复买家」。
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\V6MaintenanceMiddleware;
use app\common\middleware\V6PlatformAuthMiddleware;
use think\facade\Route;

Route::group('v6/api', function () {
    // 话术推荐：买家最近消息 → 3 条回复草稿（不发送；价格/时效承诺打「需人工确认」）
    Route::post('kefu/ai/suggest', 'v6.KefuAi/suggest')->option([
        '_auth' => true,
        '_perm' => 'kefu.view',
        '_alias' => 'AI 话术推荐',
    ]);

    // 智能摘要：长对话（>5 条）→ 一句话「买家想要什么」
    Route::post('kefu/ai/summary', 'v6.KefuAi/summary')->option([
        '_auth' => true,
        '_perm' => 'kefu.view',
        '_alias' => 'AI 会话摘要',
    ]);

    // 话术知识库（平台后台维护：增删改查；第一优先事实来源）
    Route::get('kefu/kb/list', 'v6.KefuAi/kbList')->option([
        '_auth' => true,
        '_perm' => 'kefu.view',
        '_alias' => '话术库列表',
    ]);
    Route::post('kefu/kb/save', 'v6.KefuAi/kbSave')->option([
        '_auth' => true,
        '_perm' => 'kefu.reply',
        '_alias' => '保存客服话术',
    ]);
    Route::post('kefu/kb/remove', 'v6.KefuAi/kbRemove')->option([
        '_auth' => true,
        '_perm' => 'kefu.reply',
        '_alias' => '删除客服话术',
    ]);
})->middleware(AllowOriginMiddleware::class)
    ->middleware(V6MaintenanceMiddleware::class, 'platform')
    ->middleware(V6PlatformAuthMiddleware::class);
