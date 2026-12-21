<?php
// +----------------------------------------------------------------------
// | 每食达：超管后台拉取 join 已通过入驻申请（O-58）
// | 路由：POST /sys/meishida/merchant-apply/pull
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\MerchantApplyPullService;
use crmeb\basic\BaseController;

class MerchantApplyPull extends BaseController
{
    public function pull()
    {
        $limit = (int)$this->request->param('limit', 100);
        $id = (int)$this->request->param('id', 0);
        $result = app()->make(MerchantApplyPullService::class)->pull([
            'limit' => $limit,
            'id' => $id,
        ]);
        return app('json')->success('拉取完成', $result);
    }
}

