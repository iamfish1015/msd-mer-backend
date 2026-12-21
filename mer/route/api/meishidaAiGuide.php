<?php
// +----------------------------------------------------------------------
// | 每食达：智能引导「问 AI」接口路由（guide.explain）
// | 路由：POST /api/meishida/ai/guide
// | 说明：route/api.php 自动 include 本目录全部文件（**不改共享路由** route/api.php / route/api/meishida.php）。
// | 鉴权：UserTokenMiddleware(..., false) 允许游客——兼容 guide-mini 现状（askAi 不带 X-Token）与
// |       admin_beta_apply 页面（无用户态）；登录用户按 uid 限流/审计，游客按 IP 哈希限流（审计仅记 guest）。
// |       接口不读任何业务数据、不接收/不返回敏感信息；如需强制登录，把 false 去掉即可（一行）。
// +----------------------------------------------------------------------

use think\facade\Route;
use app\common\middleware\UserTokenMiddleware;

Route::post('meishida/ai/guide', [app\controller\api\meishida\AiGuideController::class, 'ask'])
    ->middleware(UserTokenMiddleware::class, false);
