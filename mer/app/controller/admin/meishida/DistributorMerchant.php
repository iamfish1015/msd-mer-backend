<?php
// +----------------------------------------------------------------------
// | 每食达 P0-3：分销员↔商户绑定（平台后台）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\DistributorMerchantRepository;

class DistributorMerchant extends BaseController
{
    protected $repository;

    public function __construct(App $app, DistributorMerchantRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['distributor_uid', 'mer_id', 'status', 'merchant_confirm']);
        return app('json')->success($this->repository->lst($where, (int)$page, (int)$limit));
    }

    public function save()
    {
        $data = $this->request->params([
            'distributor_uid', 'mer_id', 'bound_by_uid', 'source', 'effective_from', 'remark'
        ]);
        return app('json')->success($this->repository->save($data));
    }

    public function confirm($id)
    {
        $confirm = (int)$this->request->param('merchant_confirm', 1);
        $this->repository->confirm((int)$id, $confirm);
        return app('json')->success('已处理');
    }

    public function remove($id)
    {
        $this->repository->remove((int)$id);
        return app('json')->success('已解绑');
    }
}
