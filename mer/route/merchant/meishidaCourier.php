<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户端「自建配送员」路由（仅自配送商户，且必须平台审批）
// | 状态：**骨架，未部署**（部署窗口见 07-不部署说明.md）
// | 前缀：/mer/meishida/courier/*
// | 鉴权：MerchantTokenMiddleware（mer_id 只从 token 取，**禁止入参传 mer_id**）
// |       + MerchantAuthMiddleware（菜单节点 _form）
// |       + 代码层权限码 merchant_courier.apply / delivery.view
// | 挂载：ThinkPHP 自动加载 route/merchant/*.php（与 B3 meishidaLogistics.php 同族）
// | 接口（5 条，契约见 02-后端接口契约.md §二）：
// |   POST apply        提交自建配送员申请（落 pending，不生效）
// |   GET  my-apply     我的申请（含状态 / 驳回原因）
// |   POST cancel       撤销申请（仅 pending）
// |   GET  visible      可见配送员（**只返回派给本商户订单的人**）
// |   GET  detail       单个可见配送员详情（同一套归属校验，查不到即 404）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantAuthMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use app\controller\merchant\meishida\Courier;
use app\controller\merchant\meishida\CourierVisible;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/courier', function () {

        // ---- 商户自建配送员（提交 / 我的申请 / 撤销）------------------------
        Route::post('apply', [Courier::class, 'apply'])->option([
            '_alias' => '提交自建配送员申请',
            '_form' => 'meishida/courier/apply',
        ]);
        Route::get('my-apply', [Courier::class, 'myApply'])->option([
            '_alias' => '我的配送员申请',
            '_form' => 'meishida/courier/my-apply',
        ]);
        Route::post('cancel', [Courier::class, 'cancel'])->option([
            '_alias' => '撤销配送员申请',
            '_form' => 'meishida/courier/cancel',
        ]);

        // ---- 可见配送员（红线：只返回「派给本商户订单」的人）----------------
        Route::get('visible', [CourierVisible::class, 'visible'])->option([
            '_alias' => '本商户可见配送员',
            '_form' => 'meishida/courier/visible',
        ]);
        Route::get('detail', [CourierVisible::class, 'detail'])->option([
            '_alias' => '本商户可见配送员详情',
            '_form' => 'meishida/courier/detail',
        ]);

    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(MerchantAuthMiddleware::class)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
