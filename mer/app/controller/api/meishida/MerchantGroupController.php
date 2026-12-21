<?php
// +----------------------------------------------------------------------
// | 每食达二开：C 端商户分组（D-545 / J2）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantGroupRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantGroupController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantGroupRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        return app('json')->success($this->repository->publicGroups());
    }

    public function merchants()
    {
        return app('json')->success($this->repository->publicMerchants(
            (int)$this->request->param('group_id', 0)
        ));
    }
}
