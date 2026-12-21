<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · GET /m6/api/workbench（商户工作台，只读，强制本店）
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6Support;
use app\common\services\v6\V6WorkbenchService;
use crmeb\basic\BaseController;
use think\App;

class Workbench extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function index()
    {
        $merId = (int)$this->request->merId();
        /** @var V6WorkbenchService $svc */
        $svc = app()->make(V6WorkbenchService::class);
        $data = $svc->merchant($merId);
        return V6Support::ok($data, (array)($data['degraded'] ?? []));
    }
}
