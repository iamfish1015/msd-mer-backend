<?php
// +----------------------------------------------------------------------
// | 每食达：天天砍价（D-794 / 基准卡 82）
// | 路由：/api/meishida/bargain/{list,detail,rules,start,help,mine}
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaBargainRepository;
use crmeb\basic\BaseController;
use think\App;

class BargainController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaBargainRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return $this->request->isLogin() ? (int)$this->request->uid() : 0;
    }

    private function deviceId(): string
    {
        return trim((string)$this->request->header('X-Device-Id', ''));
    }

    private function ip(): string
    {
        return (string)$this->request->ip();
    }

    public function lst()
    {
        return app('json')->success($this->repository->getList($this->uid()));
    }

    public function detail()
    {
        $bargainId = (int)$this->request->param('bargain_id', 0);
        if ($bargainId <= 0) return app('json')->fail('缺少砍价ID');
        return app('json')->success($this->repository->detail($this->uid(), $bargainId));
    }

    public function rules()
    {
        return app('json')->success($this->repository->rules());
    }

    public function start()
    {
        $activityId = (int)$this->request->param('activity_id', 0);
        if ($activityId <= 0) return app('json')->fail('缺少活动ID');
        return app('json')->success($this->repository->start($this->uid(), $activityId, $this->deviceId(), $this->ip()));
    }

    public function help()
    {
        $bargainId = (int)$this->request->param('bargain_id', 0);
        if ($bargainId <= 0) return app('json')->fail('缺少砍价ID');
        return app('json')->success($this->repository->help($this->uid(), $bargainId, $this->deviceId(), $this->ip()));
    }

    public function mine()
    {
        return app('json')->success($this->repository->mine($this->uid()));
    }
}
