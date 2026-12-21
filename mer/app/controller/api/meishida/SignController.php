<?php
// +----------------------------------------------------------------------
// | 每食达二开：G5 签到 + 积分接口（D-513）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaSignRepository;
use crmeb\basic\BaseController;
use think\App;

class SignController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaSignRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 签到中心信息 */
    public function info()
    {
        return app('json')->success($this->repository->info((int)$this->request->uid()));
    }

    /** 签到 */
    public function create()
    {
        $data = $this->repository->sign((int)$this->request->uid());
        return app('json')->success($data, '签到成功');
    }

    /** 积分明细 */
    public function integralRecords()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->integralRecords((int)$this->request->uid(), $page, $limit));
    }
}
