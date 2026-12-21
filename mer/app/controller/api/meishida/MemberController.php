<?php
// +----------------------------------------------------------------------
// | 每食达二开：G8 会员（买家 0 元开通，D-527）
// | 路由：/api/meishida/member/*（UserTokenMiddleware）
// | 2026-12-12 方案 B：status 返回 等级+进度+方案+权益；join 支持 plan_id（仅 0 元）；
// |             新增 benefits 返回我的权益与发放记录。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaMemberRepository;
use crmeb\basic\BaseController;
use think\App;

class MemberController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaMemberRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function plans()
    {
        return app('json')->success($this->repository->plans());
    }

    public function status()
    {
        return app('json')->success($this->repository->status((int)$this->request->uid()));
    }

    public function benefits()
    {
        return app('json')->success($this->repository->benefits((int)$this->request->uid()));
    }

    public function join()
    {
        $planId = (int)$this->request->param('plan_id', 0);
        $ret = $this->repository->joinBuyer((int)$this->request->uid(), ['plan_id' => $planId]);
        return app('json')->success($ret, '开通成功');
    }
}
