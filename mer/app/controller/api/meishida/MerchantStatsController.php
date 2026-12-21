<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家经营指标接口（阶段 4 / B2）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\MerchantStatsRepository;
use crmeb\basic\BaseController;

class MerchantStatsController extends BaseController
{
    public function stats()
    {
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), 'dashboard_view');
        $data = app()->make(MerchantStatsRepository::class)->stats((int)$staff['mer_id']);
        return app('json')->success($data);
    }
}
