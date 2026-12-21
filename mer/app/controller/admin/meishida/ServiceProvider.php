<?php
// +----------------------------------------------------------------------
// | 每食达 P1-3：服务商管理（平台 PC）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\ServiceProviderRepository;
use crmeb\basic\BaseController;
use think\App;

class ServiceProvider extends BaseController
{
    protected $repository;

    public function __construct(App $app, ServiceProviderRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword']);
        $where['page'] = $page;
        $where['limit'] = $limit;
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $uid = (int)$this->request->param('uid', 0);
        return app('json')->success($this->repository->adminDetail($uid));
    }
}
