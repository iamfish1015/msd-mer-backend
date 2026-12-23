<?php

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantContactRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantContactController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantContactRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function detail()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        if ($merId <= 0) return app('json')->fail('品牌参数错误');
        return app('json')->success($this->repository->forBuyer($merId));
    }

    public function log()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        $scene = (string)$this->request->param('scene', 'shop');
        $action = (string)$this->request->param('action', 'view');
        $orderId = (int)$this->request->param('order_id', 0);
        $this->repository->log(
            $merId,
            (int)$this->request->uid(),
            $scene,
            $action,
            $orderId,
            (string)$this->request->ip(),
            (string)$this->request->header('user-agent', '')
        );
        return app('json')->success([]);
    }
}
