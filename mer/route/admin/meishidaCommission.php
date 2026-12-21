<?php
// +----------------------------------------------------------------------
// | 每食达：A7-4 可调参数配置（D-625）
// | 前缀：/sys/meishida/commission
// | 2026-12-13 补缺恢复：生产缺本路由文件，后台参数配置页所有接口 404。
// | 说明：旧 A1/A2「SKU 佣金池 + 角色份额」接口已随 2026-12-11
// |      《27-佣金体系-废除与现行清单》停用归档，本文件不再挂载 pool/share；
// |      仅保留参数表 eb_meishida_commission_config 的读写端点（后台参数页使用）。
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/commission', function () {
        Route::get('config', '/config')->option(['_alias' => '佣金参数', '_auth' => true, '_form' => 'meishida/commission/config']);
        Route::post('config/save', '/configSave')->option(['_alias' => '保存佣金参数', '_auth' => true, '_form' => 'meishida/commission/config/save']);
        // 兼容简写（部署机冒烟用例按 POST /sys/meishida/commission/save 执行）
        Route::post('save', '/configSave')->option(['_alias' => '保存佣金参数', '_auth' => true, '_form' => 'meishida/commission/config/save']);
    })->prefix('admin.meishida.Commission');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
