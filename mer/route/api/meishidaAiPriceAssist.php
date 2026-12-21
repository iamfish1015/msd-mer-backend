<?php
// +----------------------------------------------------------------------
// | 每食达 · AI 填价助手（1.0.268）路由（新增独立文件；不改共享 route/api/meishida.php）
// | 前缀：/api/meishida/ai/*
// | 自动加载：route/api.php 每次请求 scandir 自动 include 本目录全部文件（无需重启即可生效）
// | 鉴权：UserTokenMiddleware（X-Token；未登录=既有「请登录」）；商户 staff 校验在服务层
// | 说明：
// |   - GET  /api/meishida/ai/price-assist/config      开关/限额/预算（别名 /price-assist-config）
// |   - POST /api/meishida/ai/price-assist             站内同品类参考区间 + AI/模板说明
// |   - 只返回参考/说明，不重算价、不写商品/档位/审核/业务表；开关默认关（msd_ai_price_assist_enabled）
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/ai', function () {
    Route::get('price-assist/config', [app\controller\api\meishida\AiPriceAssistController::class, 'config']);
    Route::get('price-assist-config', [app\controller\api\meishida\AiPriceAssistController::class, 'config']);
    Route::post('price-assist', [app\controller\api\meishida\AiPriceAssistController::class, 'assist']);
})->middleware(UserTokenMiddleware::class);
