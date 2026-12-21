<?php
// +----------------------------------------------------------------------
// | 每食达 · 入驻 AI 陪跑 + 补件助手 路由（W2 / 1.0.267）
// | 说明：route/api.php 自动 include 本目录全部文件；本文件为新增，不改共享 route/api/meishida.php。
// | 前缀：/api/meishida/ai；全部挂 UserTokenMiddleware（登录用户；X-Token）。
// | 接口：
// |   GET  /api/meishida/ai/join-meta           入口元信息（开关/版本/免责声明；开关关也 200）
// |   POST /api/meishida/ai/join-guide          第 1/2/3 步陪跑：类目 Top3/店名/时段/缺项/资质清单
// |   POST /api/meishida/ai/join-fix            补件/驳回助手（读取本人 status 3/4 申请，只读）
// |   POST /api/meishida/ai/join-material-check 可选：图片本地规则检查（仅槽位/宽高/字节数；不收 URL/文件）
// |   POST /api/meishida/ai/join-feedback       采纳/复制回填（只写 AI 日志）
// | 开关：msd_ai_join_guide_enabled 默认 '0'；关 → 除 join-meta 外全部 403（不调模型、不写日志）。
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;

Route::group('meishida/ai', function () {
    Route::get('join-meta', [app\controller\api\meishida\AiJoinController::class, 'meta']);
    Route::post('join-guide', [app\controller\api\meishida\AiJoinController::class, 'guide']);
    Route::post('join-fix', [app\controller\api\meishida\AiJoinController::class, 'fix']);
    Route::post('join-material-check', [app\controller\api\meishida\AiJoinController::class, 'materialCheck']);
    Route::post('join-feedback', [app\controller\api\meishida\AiJoinController::class, 'feedback']);
})->middleware(UserTokenMiddleware::class);
