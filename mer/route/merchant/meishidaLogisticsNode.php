<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13 · 配送员打卡路由（/mer/meishida/logistics/node/*）
// | 状态：**骨架，未部署**（部署窗口见 checkin/06-不部署说明.md）
// | 挂载：ThinkPHP 自动加载 route/merchant/*.php（与 B3 meishidaLogistics.php 同族）
// | 鉴权：MerchantTokenMiddleware（mer_id 只从 token 取，禁止入参传 mer_id）
// |       + AllowOriginMiddleware + LogMiddleware
// |       不用 MerchantAuthMiddleware：这两条是给小程序「配送员工作台」用的，
// |       未注册后台菜单节点会被它 403；权限改由控制器里的 perm code 兜（logistics.node_report/view）。
// | 接口（3 条，契约见 checkin/01-节点与接口契约.md）：
// |   POST report     6 类节点上报（order_id 或 batch_id + node_type + lat/lng/remark/photo）
// |   GET  progress   单订单 6 步进度（小程序按钮状态）
// |   GET  steps      6 类节点定义（话术/顺序/是否批次级）
// +----------------------------------------------------------------------

use app\common\middleware\AllowOriginMiddleware;
use app\common\middleware\LogMiddleware;
use app\common\middleware\MerchantTokenMiddleware;
use app\controller\merchant\meishida\LogisticsNode;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/logistics/node', function () {
        Route::post('report', [LogisticsNode::class, 'report'])->option([
            '_alias' => '配送员打卡上报',
        ]);
        Route::get('progress', [LogisticsNode::class, 'progress'])->option([
            '_alias' => '配送员打卡进度',
        ]);
        Route::get('steps', [LogisticsNode::class, 'steps'])->option([
            '_alias' => '配送员打卡节点定义',
        ]);
    });
})->middleware(MerchantTokenMiddleware::class, true)
    ->middleware(AllowOriginMiddleware::class)
    ->middleware(LogMiddleware::class);
