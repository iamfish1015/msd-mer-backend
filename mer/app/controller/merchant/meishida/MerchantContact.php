<?php

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\MerchantContactRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantContact extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantContactRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function detail()
    {
        return app('json')->success($this->repository->get((int)$this->request->merId()));
    }

    public function save()
    {
        $data = $this->request->params(['contact_phone', 'contact_wechat', 'wechat_qr', 'service_time', 'is_show']);
        return app('json')->success($this->repository->save((int)$this->request->merId(), $data));
    }
}
