<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 兼容入口 · 商户端「本单分润明细」（旧 /mer 前缀）
// |   GET /mer/meishida/order/profit-detail?order_id=123
// | 说明：V5/V6 商户 PC 走 /m6/api/order/profit-detail（新 BFF）；
// |       本文件只为兼容旧 /mer 前缀调用方（同一仓储、同一口径）。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\ProfitDetailRepository;
use crmeb\basic\BaseController;
use think\App;

class OrderProfit extends BaseController
{
    /** @var ProfitDetailRepository */
    private $repo;

    public function __construct(App $app, ProfitDetailRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    public function detail()
    {
        $merId = 0;
        try {
            $merId = (int)$this->request->merId();
        } catch (\Throwable $e) {
            $merId = 0;
        }
        if ($merId <= 0) {
            return app('json')->make(401, '未登录或登录已过期');
        }
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return app('json')->make(400, '请提供 order_id', ['error_code' => 'PARAM_INVALID', 'field' => 'order_id']);
        }
        $res = $this->repo->detail($orderId, [
            'kind' => ProfitDetailRepository::ROLE_MERCHANT,
            'mer_id' => $merId,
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
