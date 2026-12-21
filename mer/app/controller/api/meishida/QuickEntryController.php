<?php
// +----------------------------------------------------------------------
// | 每食达 D-3：角色快捷入口（小程序）
// | 路由：GET /api/meishida/quick-entry/lst
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\QuickEntryRepository;
use crmeb\basic\BaseController;
use think\App;

class QuickEntryController extends BaseController
{
    protected $repository;

    public function __construct(App $app, QuickEntryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        // P2-2：商户角色入口改由后端按当前登录员工的 role/group 过滤后下发（前端交集保留作双保险）
        return app('json')->success($this->repository->userList(
            (string)$this->request->param('role_key', ''),
            (int)$this->request->uid()
        ));
    }
}
