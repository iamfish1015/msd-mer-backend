<?php
// +----------------------------------------------------------------------
// | 每食达二开：G7 开屏/弹窗/专题首屏（D-523）
// | 路由：/api/meishida/promo/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaPromoRepository;
use crmeb\basic\BaseController;
use think\App;

class PromoController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPromoRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function boot()
    {
        return app('json')->success($this->repository->boot((int)$this->request->uid()));
    }

    public function topic($id)
    {
        return app('json')->success($this->repository->topic((int)$id));
    }
}
