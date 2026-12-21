<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/refund/list（平台退款/售后工单列表，只读）
// +----------------------------------------------------------------------
// | 路由：主路径 /v6/api/refund/list；别名 /v6/api/order/refund/list
// |   （前端 wire-up 表第 6 行 fetchTickets 预留的是 /v6/api/order/refund/list，
// |    两条路由指向同一控制器方法，前端接哪条都能用；主路径以老板任务书为准。）
// | 权限码：order.refund.audit|order.view（任一即可；都没有 → 403 + missing=order.refund.audit）
// | 只读：不写业务表、不写审计表（GET）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6RefundService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Refund extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        [$sort, $dir] = V6Support::sortField(
            $this->request,
            ['create_time', 'audit_time', 'amount', 'status', 'after_sale_id'],
            'create_time',
            'desc'
        );
        $params = [
            'page' => $page,
            'pageSize' => $pageSize,
            'sort' => $sort,
            'order' => $dir,
            'status' => $this->request->param('status', 'all'),
            'refund_status' => trim((string)$this->request->param('refund_status', '')),
            'type' => trim((string)$this->request->param('type', '')),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'start_time' => trim((string)$this->request->param('start_time', '')),
            'end_time' => trim((string)$this->request->param('end_time', '')),
        ];

        /** @var V6RefundService $svc */
        $svc = app()->make(V6RefundService::class);
        $res = $svc->platformList($params);

        if (isset($res['error'])) {
            $err = $res['error'];
            return V6Support::err(400, 'PARAM_INVALID', (string)($err['msg'] ?? '参数错误'), [
                'field' => (string)($err['field'] ?? ''),
            ]);
        }

        return V6Support::ok([
            'list' => $res['list'],
            'total' => $res['total'],
            'page' => $res['page'],
            'pageSize' => $res['pageSize'],
            'summary' => $res['summary'],
            'caliber' => $res['caliber'],
        ], (array)($res['degraded'] ?? []));
    }
}
