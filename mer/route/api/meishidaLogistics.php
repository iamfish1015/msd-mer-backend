<?php
// +----------------------------------------------------------------------
// | 每食达 B3：小程序/H5 履约路由（自动加载：route/api/*.php，由 route/api.php include）
// | OWNER: b3-be-core（全部路由一次性注册；业务方法由 flow-a/flow-b 填充）
// | 前缀：/api/meishida/logistics/*、/api/meishida/order/print
// | 鉴权：UserTokenMiddleware（config 为可选登录；其余必须 X-Token）
// | 说明：P1 接口（receipt/ocr 等）P0 不注册。
// +----------------------------------------------------------------------

use app\common\middleware\UserTokenMiddleware;
use think\facade\Route;
use app\controller\api\meishida\LogisticsBuyerController;
use app\controller\api\meishida\LogisticsConfigController;
use app\controller\api\meishida\LogisticsCourierController;
use app\controller\api\meishida\LogisticsExceptionController;
use app\controller\api\meishida\LogisticsMerchantController;
use app\controller\api\meishida\LogisticsOperatorController;
use app\controller\api\meishida\LogisticsPrintController;
use app\controller\api\meishida\LogisticsWarehouseController;

// ---------------------------------------------------------------------
// 公开/可选登录：配置与指南开关（enabled 实时返回；关闭时数据仍可读）
// ---------------------------------------------------------------------
Route::group('meishida/logistics', function () {
    Route::get('config', [LogisticsConfigController::class, 'config']);
})->middleware(UserTokenMiddleware::class, false);

// ---------------------------------------------------------------------
// 登录用户（买家 / 商户员工 / 履约操作员 / 平台运营账号）
// ---------------------------------------------------------------------
Route::group('meishida/logistics', function () {
    // 操作员列表（按 token uid）
    Route::get('operator/mine', [LogisticsOperatorController::class, 'mine']);

    // 商户同城订单列表
    Route::get('merchant/orders', [LogisticsMerchantController::class, 'orders']);

    // 仓/网点：收货 / 分拣 / 批次 / 交接 / 导出
    Route::post('receive', [LogisticsWarehouseController::class, 'receive']);
    Route::post('sort', [LogisticsWarehouseController::class, 'sort']);
    Route::post('batch/create', [LogisticsWarehouseController::class, 'batchCreate']);
    Route::get('batch/list', [LogisticsWarehouseController::class, 'batchList']);
    Route::get('batch/detail', [LogisticsWarehouseController::class, 'batchDetail']);
    Route::post('handover', [LogisticsWarehouseController::class, 'handover']);
    Route::get('export', [LogisticsWarehouseController::class, 'export']);

    // 网点：送达
    Route::post('deliver', [LogisticsCourierController::class, 'deliver']);

    // 买家：签收 / 轨迹
    Route::post('sign', [LogisticsBuyerController::class, 'sign']);
    Route::get('trace', [LogisticsBuyerController::class, 'trace']);

    // 异常登记/列表/处置
    Route::post('exception/create', [LogisticsExceptionController::class, 'create']);
    Route::get('exception/list', [LogisticsExceptionController::class, 'lst']);
    Route::post('exception/resolve', [LogisticsExceptionController::class, 'resolve']);

    // 回单/运单（仓/平台）
    Route::post('receipt', [LogisticsPrintController::class, 'receipt']);
})->middleware(UserTokenMiddleware::class);

// ---------------------------------------------------------------------
// 打单（施工单 §4.2：/api/meishida/order/print；商户员工或仓操作员）
// ---------------------------------------------------------------------
Route::group('meishida/order', function () {
    Route::post('print', [LogisticsPrintController::class, 'print']);
})->middleware(UserTokenMiddleware::class);
