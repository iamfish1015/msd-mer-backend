<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/workbench（平台工作台，只读）
// +----------------------------------------------------------------------
// | 权限码：workbench.view（路由声明）；超管直通
// +----------------------------------------------------------------------

namespace app\controller\v6;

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
        /** @var V6WorkbenchService $svc */
        $svc = app()->make(V6WorkbenchService::class);
        $data = $svc->platform();
        return V6Support::ok($data, (array)($data['degraded'] ?? []));
    }
}
