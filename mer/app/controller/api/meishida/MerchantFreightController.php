<?php
// +----------------------------------------------------------------------
// | 每食达二开：卖家运费设置（D-787，修改走平台审核）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantFreightRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantFreightController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantFreightRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function detail()
    {
        return app('json')->success($this->repository->detailByUid((int)$this->request->uid()));
    }

    public function save()
    {
        return app('json')->success($this->repository->saveByUid((int)$this->request->uid(), [
            'free_min_qty' => (int)$this->request->param('free_min_qty', 2),
            'first_price' => (float)$this->request->param('first_price', 3.5),
        ]));
    }
}
