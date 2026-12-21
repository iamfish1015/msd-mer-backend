<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「运营 AI 助手 + AI 生图」路由
// | 前缀：/sys/meishida/ai/admin
// | 权限：
// |   - GET  status       仅登录（_auth=false；无 _form），各角色可查；服务层按角色/开关/节点返回 can_use；
// |   - POST assist       _form=meishida/ai-admin/use（中间件）；控制器再按 task 校验
// |                       meishida/ai-admin/{config|owner|form|notify}；
// |   - POST feedback     _form=meishida/ai-admin/use；
// |   - POST image        AI 生图创建：_form=meishida/ai-admin/use + 控制器校验 meishida/ai-admin/image；
// |   - GET  image-status AI 生图查询/转存：_form=meishida/ai-admin/use + 控制器校验 meishida/ai-admin/image。
// | 节点（SQL：12367 隐藏组 + 12368-12372；12363-12366 归 lookup；12373-12377 预留后续扩展）：
// |   12367 权限 · 后台 AI 助手            meishida/ai-admin/use
// |   12368 权限 · 参数配置                meishida/ai-admin/config
// |   12369 权限 · 商户归属/角色绑定       meishida/ai-admin/owner
// |   12370 权限 · 商品代录/编辑           meishida/ai-admin/form
// |   12371 权限 · 通知配置/公告           meishida/ai-admin/notify
// |   12372 权限 · 图片生成                meishida/ai-admin/image
// |   （pid=12367，is_show=0,is_menu=0,is_mer=0,is_agent=0；role21 默认授；role22 默认无；超管绕过）
// | 加载：route/admin.php 自动 scandir include 本目录，无需注册。
// | 说明：不新增侧栏菜单（is_menu=0）；入口由前端按 status 的 enabled/can_use 显示。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/ai/admin', function () {
        // 状态：登录即可查（入口显隐/灰度判断）；无权限节点；不调模型、不写库
        Route::get('status', '/status')->name('meishidaAiAdminStatus')->option([
            '_alias' => '后台 AI 助手状态', '_auth' => false,
        ]);
        // 解释/建议/草稿：只读，不自动保存/提交/发送；_form 节点 + 控制器任务节点二次校验
        Route::post('assist', '/assist')->name('meishidaAiAdminAssist')->option([
            '_alias' => '后台 AI 助手（只读解释/建议/草稿）', '_auth' => true, '_form' => 'meishida/ai-admin/use',
        ]);
        // 采纳/反馈回填（仅写 AI 审计表）
        Route::post('feedback', '/feedback')->name('meishidaAiAdminFeedback')->option([
            '_alias' => '后台 AI 助手采纳反馈', '_auth' => true, '_form' => 'meishida/ai-admin/use',
        ]);
    })->prefix('admin.meishida.AiAdminController');
    Route::group('meishida/ai/admin', function () {
        // AI 生图（商品管理配合）：创建异步任务 / 查询+转存；只候选，不写商品
        // 同一 URL 前缀下独立控制器（避免与 AiAdminController 方法重名）
        Route::post('image', '/create')->name('meishidaAiAdminImageCreate')->option([
            '_alias' => '后台 AI 生图（创建异步任务）', '_auth' => true, '_form' => 'meishida/ai-admin/use',
        ]);
        Route::get('image-status', '/status')->name('meishidaAiAdminImageStatus')->option([
            '_alias' => '后台 AI 生图（查询/转存）', '_auth' => true, '_form' => 'meishida/ai-admin/use',
        ]);
    })->prefix('admin.meishida.AiAdminImageController');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
