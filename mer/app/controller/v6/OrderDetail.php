<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 订单详情控制器
// |   GET /v6/api/order/detail/{order_id}   路径写法（前端主用）
// |   GET /v6/api/order/detail?order_id=    查询写法
// |   GET /v6/api/order/detail?order_sn=    查询写法（订单号精确）
// | 权限：路由声明 order.view；敏感块（地址/流水号/成本）在 service 内按
// |       order.detail.view / product.cost.view 二次判权，缺码返回 null + degraded。
// | 404 口径：不存在 / 不在数据范围 / 测试单且非超管 → **同构 404**（不泄漏存在性）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6OrderDetailService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class OrderDetail extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function detail($order_id = null)
    {
        $admin = (array)$this->request->adminInfo();

        $pathId = (int)($order_id ?? 0);
        $queryId = (int)$this->request->param('order_id', 0);
        $orderId = $pathId > 0 ? $pathId : $queryId;
        $orderSn = trim((string)$this->request->param('order_sn', ''));
        if ($orderSn === '') {
            $orderSn = trim((string)$this->request->param('sn', ''));
        }

        if ($orderId <= 0 && $orderSn === '') {
            return V6Support::err(400, 'PARAM_INVALID', '请提供 order_id（路径或查询参数）或 order_sn', [
                'field' => 'order_id',
            ]);
        }

        // include_test：仅超管可用（与 /order/list 同口径）
        $wantTest = (int)$this->request->param('include_test', 0) === 1;
        $includeTest = $wantTest && V6PlatformPermService::isSuper($admin);

        /** @var V6OrderDetailService $svc */
        $svc = app()->make(V6OrderDetailService::class);
        $res = $svc->detail(['order_id' => $orderId, 'order_sn' => $orderSn], $admin, $includeTest);

        if (empty($res['found'])) {
            if ((string)$res['reason'] === 'missing_key') {
                return V6Support::err(400, 'PARAM_INVALID', '订单标识缺失', ['field' => 'order_id']);
            }
            return V6Support::err(404, 'ORDER_NOT_FOUND', '订单不存在或不在当前数据范围');
        }

        $degraded = (array)$res['degraded'];
        if ($wantTest && !$includeTest) {
            $degraded[] = 'order.include_test';
        }
        return V6Support::ok($res['data'], array_values(array_unique($degraded)));
    }
}
