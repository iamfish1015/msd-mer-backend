<?php
// +----------------------------------------------------------------------
// | 每食达二开：金币体系 G0（规则与接口，D-711 / D-714）
// | 路由：/api/meishida/coin/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaCoinRepository;
use crmeb\basic\BaseController;
use think\App;

class CoinController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaCoinRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function config()
    {
        return app('json')->success($this->repository->config());
    }

    public function summary()
    {
        return app('json')->success($this->repository->summary((int)$this->request->uid()));
    }

    public function flow()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->flow((int)$this->request->uid(), $page, $limit));
    }

    public function sign()
    {
        return app('json')->success($this->repository->sign((int)$this->request->uid()));
    }

    public function signBoard()
    {
        return app('json')->success($this->repository->signBoard((int)$this->request->uid()));
    }

    public function tasks()
    {
        return app('json')->success($this->repository->tasks((int)$this->request->uid()));
    }

    public function claimTask()
    {
        $taskId = (int)$this->request->param('task_id', 0);
        return app('json')->success($this->repository->claimTask((int)$this->request->uid(), $taskId));
    }

    public function coupons()
    {
        return app('json')->success($this->repository->coupons((int)$this->request->uid()));
    }

    public function exchange()
    {
        $couponId = (int)$this->request->param('coupon_id', 0);
        return app('json')->success($this->repository->exchangeCoupon((int)$this->request->uid(), $couponId));
    }

    public function lottery()
    {
        return app('json')->success($this->repository->lotteryInfo((int)$this->request->uid()));
    }

    public function lotteryDraw()
    {
        return app('json')->success($this->repository->lotteryDraw((int)$this->request->uid()));
    }

    public function lotteryRedeem()
    {
        return app('json')->success($this->repository->lotteryRedeem((int)$this->request->uid()));
    }

    public function rebateClaim()
    {
        return app('json')->success($this->repository->claimRebate((int)$this->request->uid()));
    }
}
