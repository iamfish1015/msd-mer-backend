<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「本单分润明细」
// |   GET /m6/api/order/profit-detail?order_id=123
// +----------------------------------------------------------------------
// | 隔离：mer_id 只取会话（request->merId()），前端传 mer_id 一律忽略。
// | 可见范围：只允许「本店是绑定方 / 成交方」的订单；否则 403 PROFIT_NOT_RELATED（不泄漏他人金额）。
// | 权限：profit.bill.view（分润/账单类敏感数据；仅店主或店主显式授权该权限码的员工可读；默认员工 403）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\ProfitDetailRepository;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class OrderProfitDetail extends BaseController
{
    /** @var ProfitDetailRepository */
    private $repo;

    public function __construct(App $app, ProfitDetailRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET /m6/api/order/profit-detail */
    public function detail()
    {
        $merId = 0;
        try {
            $merId = (int)$this->request->merId();
        } catch (\Throwable $e) {
            $merId = 0;
        }
        if ($merId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '请提供 order_id', ['field' => 'order_id']);
        }
        $res = $this->repo->detail($orderId, [
            'kind' => ProfitDetailRepository::ROLE_MERCHANT,
            'mer_id' => $merId,
        ]);
        if (empty($res['ok'])) {
            return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['msg'], (array)$res['data']);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (array)($res['degraded_detail'] ?? []),
        ]);
    }

    /** GET /m6/api/order/profit-detail/badge?order_id=（列表角标：该单本店是否有分润） */
    public function badge()
    {
        $merId = 0;
        try {
            $merId = (int)$this->request->merId();
        } catch (\Throwable $e) {
            $merId = 0;
        }
        $orderId = (int)$this->request->param('order_id', 0);
        if ($merId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        return V6Support::ok($this->repo->merchantBadge($orderId, $merId));
    }
}
