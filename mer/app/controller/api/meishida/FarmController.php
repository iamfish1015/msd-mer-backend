<?php
// +----------------------------------------------------------------------
// | 每食达二开：达达冰雪家园 M3 接口
// | 路由：/api/meishida/farm/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaFarmRepository;
use crmeb\basic\BaseController;
use think\App;

class FarmController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaFarmRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function status()
    {
        $plotId = (int)$this->request->param('plot_id', 0);
        return app('json')->success($this->repository->status((int)$this->request->uid(), $plotId));
    }

    /** M4：我的家园（雪屋 + 四块地 + 仓库占位） */
    public function home()
    {
        return app('json')->success($this->repository->home((int)$this->request->uid()));
    }

    /** M4：四块地摘要 */
    public function plots()
    {
        return app('json')->success($this->repository->plots((int)$this->request->uid()));
    }

    public function water()
    {
        $plotId = (int)$this->request->param('plot_id', 0);
        return app('json')->success($this->repository->water((int)$this->request->uid(), $plotId));
    }

    public function fert()
    {
        $plotId = (int)$this->request->param('plot_id', 0);
        return app('json')->success($this->repository->fert((int)$this->request->uid(), $plotId));
    }

    public function harvest()
    {
        $plotId = (int)$this->request->param('plot_id', 0);
        return app('json')->success($this->repository->harvest((int)$this->request->uid(), $plotId));
    }
}
