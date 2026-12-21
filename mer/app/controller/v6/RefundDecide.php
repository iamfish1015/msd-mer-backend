<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 退款/售后处置控制器
// |   POST /v6/api/refund/decide
// |   入参：after_sale_id（兼容 id / refund_id）、decision=agree|refuse、
// |         approved_amount（同意时可空=按申请金额）、reason（驳回必填 ≥4 字）
// |   幂等：X-Idempotency-Key 头 / idempotency_key / request_id 任一；缺省走服务端指纹。
// | 权限：路由声明 order.refund.audit
// | 资金：走既有 B2bRefundService 链路（service 层复用仓库，不写资金逻辑）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6RefundDecideService;
use crmeb\basic\BaseController;
use think\App;

class RefundDecide extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function decide()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();

        $afterSaleId = (int)$this->request->param('after_sale_id', 0);
        if ($afterSaleId <= 0) {
            $afterSaleId = (int)$this->request->param('refund_id', 0);
        }
        if ($afterSaleId <= 0) {
            $afterSaleId = (int)$this->request->param('id', 0);
        }

        $params = [
            'after_sale_id' => $afterSaleId,
            'decision' => (string)$this->request->param('decision', ''),
            'approved_amount' => $this->request->param('approved_amount', null),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];

        /** @var V6RefundDecideService $svc */
        $svc = app()->make(V6RefundDecideService::class);
        $res = $svc->decide($admin, $adminId, $params);

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
