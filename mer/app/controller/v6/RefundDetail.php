<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 退款单详情控制器
// |   GET /v6/api/refund/detail?refund_id=1
// |   兼容别名：?id= / ?after_sale_id= / ?refund_order_id=（前端 4 种写法都命中）
// | 权限：路由声明 order.refund.audit|order.view（任一即可）
// | 404：不存在 → 404 REFUND_NOT_FOUND；参数缺失 → 400 PARAM_INVALID
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6RefundDetailService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class RefundDetail extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function detail()
    {
        $refundId = (int)$this->request->param('refund_id', 0);
        if ($refundId <= 0) {
            $refundId = (int)$this->request->param('after_sale_id', 0);
        }
        if ($refundId <= 0) {
            $refundId = (int)$this->request->param('id', 0);
        }
        $refundOrderId = (int)$this->request->param('refund_order_id', 0);

        if ($refundId <= 0 && $refundOrderId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '请提供 refund_id（售后工单 ID）', ['field' => 'refund_id']);
        }

        /** @var V6RefundDetailService $svc */
        $svc = app()->make(V6RefundDetailService::class);

        // refund_order_id（本地退款单）→ 反查其售后工单
        if ($refundId <= 0 && $refundOrderId > 0) {
            try {
                $refundId = (int)\think\facade\Db::name('meishida_after_sale')
                    ->where('refund_order_id', $refundOrderId)
                    ->where('is_del', 0)
                    ->value('id');
            } catch (\Throwable $e) {
                $refundId = 0;
            }
            if ($refundId <= 0) {
                return V6Support::err(404, 'REFUND_NOT_FOUND', '退款单不存在');
            }
        }

        $res = $svc->detail($refundId);
        if (empty($res['found'])) {
            return V6Support::err(404, 'REFUND_NOT_FOUND', '退款单不存在或不在当前数据范围');
        }
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }
}
