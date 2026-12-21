<?php
// +----------------------------------------------------------------------
// | 每食达 · 发布商品 AI（W3，1.0.267）路由（新增独立文件；不改共享 route/api/meishida.php）
// | 前缀：/api/meishida/ai/*
// | 自动加载：route/api.php scandir 自动 include 本目录全部文件
// | 鉴权：UserTokenMiddleware（X-Token；未登录 401/请登录）；商户 staff 校验在服务层
// | 说明：只返回候选/建议，不写商品表、不提交审核；开关默认关（msd_ai_product_publish_enabled）
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/ai', function () {
    Route::get('product-config', [app\controller\api\meishida\AiProductPublishController::class, 'config']);
    Route::post('product-copy', [app\controller\api\meishida\AiProductPublishController::class, 'copy']);
    Route::post('product-category', [app\controller\api\meishida\AiProductPublishController::class, 'category']);
    Route::post('product-spec', [app\controller\api\meishida\AiProductPublishController::class, 'spec']);
    Route::post('product-compliance', [app\controller\api\meishida\AiProductPublishController::class, 'compliance']);
})->middleware(UserTokenMiddleware::class);
