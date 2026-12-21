<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/order/list（平台订单列表，只读）
// +----------------------------------------------------------------------
// | 权限码：order.view（路由声明）
// | include_test=1：仅超管可用（其余账号传了也按 0 处理并在 meta 声明），
// | 与已上线分润账单 can_include_test 口径一致。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6OrderService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Order extends BaseController
{
    private const SORT_WHITELIST = ['create_time', 'pay_time', 'pay_price', 'order_id'];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        $admin = (array)$this->request->adminInfo();
        $wantTest = (int)$this->request->param('include_test', 0) === 1;
        $includeTest = $wantTest && V6PlatformPermService::isSuper($admin);

        [$page, $pageSize] = V6Support::pageParams($this->request);
        [$sort, $dir] = V6Support::sortField($this->request, self::SORT_WHITELIST, 'create_time', 'desc');
        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort, $dir],
            'status' => $this->request->param('status', ''),
            'paid' => $this->request->param('paid', ''),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'start_time' => trim((string)$this->request->param('start_time', '')),
            'end_time' => trim((string)$this->request->param('end_time', '')),
            'delivery_type' => trim((string)$this->request->param('delivery_type', '')),
        ];
        if ($params['status'] === '') unset($params['status']);
        if ($params['paid'] === '') unset($params['paid']);
        if ($params['start_time'] === '') unset($params['start_time']);
        if ($params['end_time'] === '') unset($params['end_time']);
        if ($params['delivery_type'] === '') unset($params['delivery_type']);

        /** @var V6OrderService $svc */
        $svc = app()->make(V6OrderService::class);
        $res = $svc->platformList($params, $includeTest);
        $degraded = (array)$res['degraded'];
        if ($wantTest && !$includeTest) {
            $degraded[] = 'order.include_test';
        }
        return V6Support::ok($res['data'], array_values(array_unique($degraded)));
    }
}
