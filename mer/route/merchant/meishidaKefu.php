<?php
// +----------------------------------------------------------------------
// | 每食达：商家后台客服会话路由（D-553 / J11）
// | 前缀：/mer/meishida/kefu
// | V5（2026-12-17，v5-be）：新增 overview（同 /mer/meishida/message/summary）；不新增权限节点。
// | V5.1 P0（2026-12-18，商户员工权限）：
// |   - 每个客服路由补 _perm（由 MerchantPermMiddleware 统一判权，失败 HTTP 403）；
// |   - 控制器内再 assert 一次（双闸）：sessions/history/phrases/overview=kefu.view，
// |     history 置已读=kefu.read，reply=kefu.reply。
// +----------------------------------------------------------------------
use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantPermMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/kefu', function () {
        Route::get('overview', '/overview')->option(['_alias' => '商户消息汇总', '_auth' => false, '_perm' => 'kefu.view,msg.view']);
        Route::get('sessions', '/sessions')->option(['_alias' => '客服会话列表', '_auth' => false, '_perm' => 'kefu.view']);
        Route::get('history', '/history')->option(['_alias' => '客服会话历史', '_auth' => false, '_perm' => 'kefu.view']);
        // 回复：保留原 _auth（菜单节点）判定 + 新增 _perm（能力码）双闸
        Route::post('reply', '/reply')->option(['_alias' => '客服回复', '_perm' => 'kefu.reply']);
        Route::get('phrases', '/phrases')->option(['_alias' => '客服常用语', '_auth' => false, '_perm' => 'kefu.view']);
    })->prefix('merchant.meishida.Kefu');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantPermMiddleware::class)
    ->middleware(LogMiddleware::class);
