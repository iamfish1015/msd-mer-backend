<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序「本单分润明细」（买家 / 职人 / 商户主账号 各看各的）
// |   GET /api/meishida/order/profit-detail?order_id=123
// +----------------------------------------------------------------------
// | 角色判定（ProfitDetailRepository::resolveViewer）：
// |   · 分销职人（uid = 快照 distributor_uid）→ 全量 + 本人佣金
// |   · 商户主账号（merchant_admin.uid / merchant_staff.uid 命中绑定方或成交方）→ 全量 + 本店份额
// |   · 买家（uid = order.buyer_uid）→ **403 PROFIT_BUYER_FORBIDDEN，不展示分润明细**
// |     （2026-12-22 拍板：买家是下单购买者，分润属平台/商户/职人结算信息，不下发）
// |   · 其他 → 403
// | 鉴权：路由挂 UserTokenMiddleware（小程序登录 token）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\ProfitDetailRepository;
use crmeb\basic\BaseController;
use think\App;

class OrderProfitDetailController extends BaseController
{
    /** @var ProfitDetailRepository */
    private $repo;

    public function __construct(App $app, ProfitDetailRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET /api/meishida/order/profit-detail */
    public function detail()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) {
            return app('json')->make(403, '请先登录');
        }
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return app('json')->make(400, '请提供订单 ID', ['error_code' => 'PARAM_INVALID', 'field' => 'order_id']);
        }
        $res = $this->repo->detail($orderId, [
            'kind' => ProfitDetailRepository::ROLE_BUYER,
            'uid' => $uid,
        ]);
        if (empty($res['ok'])) {
            return app('json')->make((int)$res['http'], (string)$res['msg'], array_merge(
                ['error_code' => (string)$res['code']],
                (array)($res['data'] ?? [])
            ));
        }
        $data = (array)$res['data'];
        if (!empty($res['degraded'])) {
            $data['degraded'] = array_values((array)$res['degraded']);
            $data['degraded_detail'] = (array)($res['degraded_detail'] ?? []);
        }
        return app('json')->success($data);
    }
}
