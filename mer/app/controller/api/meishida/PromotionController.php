<?php
// +----------------------------------------------------------------------
// | 每食达二开：G10 大促会场（D-537）
// | 路由：/api/meishida/promotion/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaPromotionRepository;
use crmeb\basic\BaseController;
use think\App;

class PromotionController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPromotionRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function current()
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        return app('json')->success($this->repository->venue($user));
    }
}
