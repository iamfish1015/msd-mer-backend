<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序帮助中心埋点转发路由（匿名）
// | 说明：route/api.php 自动 include 本目录全部文件
// |   POST /api/meishida/help-feedback  → HelpFeedbackController::feedback
// +----------------------------------------------------------------------

use think\facade\Route;

Route::post('meishida/help-feedback', [app\controller\api\meishida\HelpFeedbackController::class, 'feedback']);
