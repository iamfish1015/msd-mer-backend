<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 同城派单（W1）
// |   POST /v6/api/fulfill/assign   _perm fulfill.batch.edit
// +----------------------------------------------------------------------
// | 批次 → 配送员（复用已部署 OpsStaffDispatchService 的 7 道闸门）；
// | 仅未发车批次可派（draft/sorting/assembled）；记录派单人与时间（统一审计 + 批次承运人 + 节点）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6write\V6FulfillAssignService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class FulfillWrite extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /v6/api/fulfill/assign */
    public function assign()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'batch_no' => trim((string)$this->request->param('batch_no', '')),
            'staff_id' => (int)$this->request->param('staff_id', 0),
            'orders' => $this->request->param('orders', null),
            'order_sns' => $this->request->param('order_sns', null),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run(V6WriteSupport::ST_FULFILL_ASSIGN, 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6FulfillAssignService $svc */
            $svc = app()->make(V6FulfillAssignService::class);
            return ['data' => $svc->assign($params, $admin, $adminId)];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
