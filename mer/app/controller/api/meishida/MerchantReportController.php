<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家经营报表（D-544 / J4，强制本店）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\ReportRepository;
use crmeb\basic\BaseController;

class MerchantReportController extends BaseController
{
    public function dashboard()
    {
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), 'dashboard_view');
        return app('json')->success(app()->make(ReportRepository::class)->dashboard(
            $this->request->params(['start', 'end', 'granularity', 'limit']),
            (int)$staff['mer_id']
        ));
    }
}
