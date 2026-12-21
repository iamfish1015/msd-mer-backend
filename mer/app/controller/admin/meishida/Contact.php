<?php

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MerchantContactRepository;
use crmeb\basic\BaseController;
use think\App;

class Contact extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantContactRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function detail($merId)
    {
        return app('json')->success($this->repository->get((int)$merId));
    }

    public function logs()
    {
        $where = $this->request->params(['mer_id', 'uid', 'order_id', 'scene', 'action', 'start_time', 'end_time']);
        return app('json')->success($this->repository->logs(
            $where,
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20)
        ));
    }
}
