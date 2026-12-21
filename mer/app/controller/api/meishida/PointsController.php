<?php
// +----------------------------------------------------------------------
// | 每食达二开：G5 积分兑换接口（D-514）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaPointsRepository;
use crmeb\basic\BaseController;
use think\App;

class PointsController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPointsRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 可兑换权益 */
    public function goods()
    {
        return app('json')->success($this->repository->goods((int)$this->request->uid()));
    }

    /** 兑换 */
    public function exchange()
    {
        $goodsId = (int)$this->request->param('goods_id');
        return app('json')->success($this->repository->exchange((int)$this->request->uid(), $goodsId), '兑换成功');
    }

    /** 我的兑换 */
    public function records()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->records((int)$this->request->uid(), $page, $limit));
    }
}
