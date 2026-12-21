<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「本单分润明细」
// |   GET /v6/api/order/profit-detail?order_id=123
// |   GET /v6/api/order/profit-detail?order_sn=xxxx（按订单号反查 order_id）
// +----------------------------------------------------------------------
// | 权限：路由声明 order.view（看订单就能看该单分润明细，与订单详情同码）。
// | include_test=1 仅超管可看测试单（与 /order/detail 同口径）。
// | 只读：不写业务表、不写审计表；金额全部来自快照（ProfitDetailRepository 内统一口径）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\ProfitDetailRepository;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class OrderProfitDetail extends BaseController
{
    /** @var ProfitDetailRepository */
    private $repo;

    public function __construct(App $app, ProfitDetailRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET /v6/api/order/profit-detail */
    public function detail()
    {
        $admin = (array)$this->request->adminInfo();
        $orderId = (int)$this->request->param('order_id', 0);
        $orderSn = trim((string)$this->request->param('order_sn', ''));
        if ($orderSn === '') {
            $orderSn = trim((string)$this->request->param('sn', ''));
        }
        if ($orderId <= 0 && $orderSn !== '') {
            try {
                $orderId = (int)Db::name('store_order')->where('order_sn', $orderSn)->value('order_id');
            } catch (\Throwable $e) {
                $orderId = 0;
            }
        }
        if ($orderId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '请提供 order_id 或 order_sn', ['field' => 'order_id']);
        }

        $wantTest = (int)$this->request->param('include_test', 0) === 1;
        $canTest = $wantTest && V6PlatformPermService::isSuper($admin);

        $res = $this->repo->detail($orderId, [
            'kind' => ProfitDetailRepository::ROLE_PLATFORM,
            'can_view_test' => $canTest,
        ]);
        if (empty($res['ok'])) {
            return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['msg'], (array)$res['data']);
        }
        $degraded = (array)($res['degraded'] ?? []);
        if ($wantTest && !$canTest) {
            $degraded[] = 'order.include_test';
        }
        return V6Support::ok($res['data'], array_values(array_unique($degraded)), [
            'degraded_detail' => (array)($res['degraded_detail'] ?? []),
        ]);
    }
}
