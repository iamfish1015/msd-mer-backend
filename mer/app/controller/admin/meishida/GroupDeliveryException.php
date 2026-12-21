<?php
// +----------------------------------------------------------------------
// | 每食达 P3-3：配送异常/丢件（平台客服）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\GroupDeliveryExceptionRepository;
use crmeb\basic\BaseController;
use think\App;

class GroupDeliveryException extends BaseController
{
    protected $repository;

    public function __construct(App $app, GroupDeliveryExceptionRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'type', 'keyword', 'overdue']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $exceptionId = (int)$this->request->param('exceptionId', 0);
        return app('json')->success($this->repository->detail($exceptionId, 0));
    }

    public function respond()
    {
        $exceptionId = (int)$this->request->param('exception_id', 0);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success($this->repository->respond($exceptionId, (int)$this->request->adminId(), $remark));
    }

    public function conclude()
    {
        $exceptionId = (int)$this->request->param('exception_id', 0);
        $data = $this->request->params(['status', 'responsibility', 'compensation_amount', 'claim_amount', 'result']);
        return app('json')->success($this->repository->conclude($exceptionId, $data, (int)$this->request->adminId()));
    }

    public function stats()
    {
        return app('json')->success($this->repository->stats());
    }
}
