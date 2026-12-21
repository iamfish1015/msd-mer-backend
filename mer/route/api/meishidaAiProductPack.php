<?php
// +----------------------------------------------------------------------
// | 每食达 · 商品一键包装露出信息（P0 · 1.0.267）路由（新增独立文件；不改共享 route/api/meishida.php）
// | 前缀：/api/meishida/ai/*
// | 自动加载：route/api.php 每次请求 scandir 自动 include 本目录全部文件（无需重启即可生效）
// | 鉴权：UserTokenMiddleware（X-Token；未登录=既有「请登录」）；商户 staff 校验在服务层
// | 说明：只返回候选/建议，不写商品表/不提交审核；开关默认关（msd_ai_product_pack_enabled）
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/ai', function () {
    Route::get('product-pack-config', [app\controller\api\meishida\AiProductPackController::class, 'config']);
    Route::post('product-pack-plan', [app\controller\api\meishida\AiProductPackController::class, 'plan']);
    Route::post('product-pack-generate', [app\controller\api\meishida\AiProductPackController::class, 'generate']);
})->middleware(UserTokenMiddleware::class);
