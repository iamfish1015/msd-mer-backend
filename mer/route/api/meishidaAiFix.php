<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品驳回修正助手（W4）路由（1.0.267）
// | 说明：route/api.php 自动 include 本目录全部文件，因此新增文件即生效；
// |       不改共享 route/api/meishida.php。全部接口需登录（X-Token）。
// | 前缀：/api/meishida/ai/*
// |   GET  product-fix-config     入口开关（不调模型/不写日志；开关=0 返回 enabled=false）
// |   POST product-fix            单商品修正建议（归属/驳回态校验；规则优先 + 模型润色；可降级）
// |   POST product-fix-summary    同因聚类摘要（可选手工批量提示；不调模型）
// |   POST product-fix-feedback   采纳/复制回填（只写 AI 日志）
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/ai', function () {
    Route::get('product-fix-config', [app\controller\api\meishida\AiProductFixController::class, 'config']);
    Route::post('product-fix', [app\controller\api\meishida\AiProductFixController::class, 'productFix']);
    Route::post('product-fix-summary', [app\controller\api\meishida\AiProductFixController::class, 'summary']);
    Route::post('product-fix-feedback', [app\controller\api\meishida\AiProductFixController::class, 'feedback']);
})->middleware(UserTokenMiddleware::class);
