<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情周报（小程序，D-792）
// | 鉴权：买家 token；返回最新已发布期次
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MarketWeeklyRepository;
use app\common\repositories\meishida\SceneHeatRepository;

class WeeklyController extends BaseController
{
    protected $repository;
    protected $sceneHeatRepository;

    public function __construct(App $app, MarketWeeklyRepository $repository, SceneHeatRepository $sceneHeatRepository)
    {
        parent::__construct($app);
        $this->repository = $repository;
        $this->sceneHeatRepository = $sceneHeatRepository;
    }

    public function weekly()
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) throw new \think\exception\ValidateException('请先登录');
        $data = $this->repository->latestPublished();
        $data['scene_heat'] = $this->sceneHeatRepository->week();
        return app('json')->success($data);
    }
}
