<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端售后处置（同意 / 拒绝）
// |   POST /m6/api/refund/decide   _perm after_sale.audit
// +----------------------------------------------------------------------
// | 幂等：X-Idempotency-Key（或 idempotency_key / request_id）；同键重放返回首次响应 + replayed:true。
// | 资金：复用 AfterSaleRepository::auditByMerchant → 既有微信退款链路，本控制器不写资金逻辑。
// | 越权红线：mer_id 只取 token；跨店 403（在幂等账本之前拦），不存在 404 同构。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\M6RefundDecideService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class RefundDecide extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /m6/api/refund/decide */
    public function decide()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }

        $all = (array)$this->request->param();
        $params = [
            'after_sale_id' => (int)($all['after_sale_id'] ?? ($all['refund_id'] ?? ($all['id'] ?? 0))),
            'decision' => (string)($all['decision'] ?? ''),
            'approved_amount' => $all['approved_amount'] ?? null,
            'reason' => (string)($all['reason'] ?? ''),
        ];

        /** @var M6RefundDecideService $svc */
        $svc = app()->make(M6RefundDecideService::class);
        $res = $svc->decide($ctx, $merId, $params);

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
