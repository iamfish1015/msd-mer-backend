<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · P0-5 商户端「员工与权限」写接口路由（2026-12-18）
// +----------------------------------------------------------------------
// | 新增文件：route/merchant/meishidaStaffAdmin.php
// |   · 由 route/merchant.php 自动 scandir+include 到 `/mer/` 组，不需要改任何既有路由文件
// |   · 前缀：/mer/meishida/staff/*
// |   · 鉴权：MerchantTokenMiddleware（未登录 401）+ MerchantAuthMiddleware（token 解析）
// |   · 判权：写权限在服务层按「店主 is_owner」强校验（403 OWNER_ONLY），
// |         不挂 _perm 是为了让越权返回明确错误码而不是中间件的通用文案；
// |         MerchantPermMiddleware 仍挂上（本文件路由未标 _perm，保持零误伤）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantPermMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/staff', function () {
        // 编辑回填（店主或持 staff.view 的账号）
        Route::get('detail', '/detail')->option(['_alias' => '员工详情', '_auth' => false]);
        // 新增 / 编辑员工（姓名 + 手机号 + 角色模板 + 权限码；is_owner 不接受外部传入）
        Route::post('save', '/save')->option(['_alias' => '新增或编辑员工', '_auth' => false]);
        // 只改权限码集合（逐码校验是否可授；红线码 403）
        Route::post('perms', '/perms')->option(['_alias' => '修改员工权限', '_auth' => false]);
        // 启用 / 停用
        Route::post('toggle', '/toggle')->option(['_alias' => '启用或停用员工', '_auth' => false]);
        // 移除（软删 is_del=1；店主行/自己不可移除）
        Route::post('remove', '/remove')->option(['_alias' => '移除员工', '_auth' => false]);
    })->prefix('merchant.MeishidaStaffAdminController');
})->middleware(AllowOriginMiddleware::class)
    ->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(MerchantPermMiddleware::class)
    ->middleware(LogMiddleware::class);
