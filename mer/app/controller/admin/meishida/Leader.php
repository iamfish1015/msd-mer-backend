<?php
// +----------------------------------------------------------------------
// | 每食达 P2-1：团长管理（平台 PC）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\LeaderRepository;
use crmeb\basic\BaseController;
use think\App;

class Leader extends BaseController
{
    protected $repository;

    public function __construct(App $app, LeaderRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['level', 'status', 'keyword']);
        return app('json')->success($this->repository->platformList($where, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $uid = (int)$this->request->param('uid', 0);
        return app('json')->success($this->repository->platformDetail($uid));
    }

    public function auditSub()
    {
        $profileId = (int)$this->request->param('profile_id', 0);
        $status = (int)$this->request->param('status', 0);
        $failMsg = (string)$this->request->param('fail_msg', '');
        return app('json')->success(
            $this->repository->auditSub($profileId, $status, $failMsg, (int)$this->request->adminId())
        );
    }

    /** L-5 结算周期设置（T+6 默认 / T+3 特批） */
    public function settleCycle()
    {
        $uid = (int)$this->request->param('uid', 0);
        $cycle = (int)$this->request->param('settle_cycle', 6);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success(
            $this->repository->setSettleCycle($uid, $cycle, $remark, (int)$this->request->adminId())
        );
    }
}
