<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端订单详情
// |   GET /m6/api/order/detail?order_id=&order_sn=
// |   GET /m6/api/order/detail/{order_id}
// | 权限：路由 order.view；mer_id 只取会话 token；跨店/不存在统一 404。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\M6OrderDetailService;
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
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $pathId = (int)($order_id ?? 0);
        $orderId = $pathId > 0 ? $pathId : (int)$this->request->param('order_id', 0);
        $orderSn = trim((string)$this->request->param('order_sn', ''));
        if ($orderSn === '') {
            $orderSn = trim((string)$this->request->param('sn', ''));
        }
        try {
            /** @var M6OrderDetailService $svc */
            $svc = app()->make(M6OrderDetailService::class);
            $res = $svc->detail(['order_id' => $orderId, 'order_sn' => $orderSn], $merId, $ctx);
        } catch (\Throwable $e) {
            try {
                \think\facade\Log::error('[m6.order.detail] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        if (empty($res['ok'])) {
            return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['msg'], $res['data']);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }
}
