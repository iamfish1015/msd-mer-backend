<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · GET /m6/api/order/list（本店订单，含剩余发货时长）
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6OrderService;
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
        $merId = (int)$this->request->merId();
        [$page, $pageSize] = V6Support::pageParams($this->request);
        [$sort, $dir] = V6Support::sortField($this->request, self::SORT_WHITELIST, 'create_time', 'desc');
        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort, $dir],
            'status' => $this->request->param('status', ''),
            'paid' => $this->request->param('paid', ''),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'start_time' => trim((string)$this->request->param('start_time', '')),
            'end_time' => trim((string)$this->request->param('end_time', '')),
        ];
        if ($params['status'] === '') unset($params['status']);
        if ($params['paid'] === '') unset($params['paid']);
        if ($params['start_time'] === '') unset($params['start_time']);
        if ($params['end_time'] === '') unset($params['end_time']);

        /** @var V6OrderService $svc */
        $svc = app()->make(V6OrderService::class);
        $res = $svc->merchantList($merId, $params);
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }
}
