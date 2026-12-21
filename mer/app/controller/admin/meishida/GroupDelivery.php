<?php
// +----------------------------------------------------------------------
// | 每食达 P3-1：邮政到团批次（平台 PC）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\GroupDeliveryRepository;
use crmeb\basic\BaseController;
use think\App;

class GroupDelivery extends BaseController
{
    protected $repository;

    public function __construct(App $app, GroupDeliveryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $batchId = (int)$this->request->param('batchId', 0);
        return app('json')->success($this->repository->detail($batchId, 0));
    }

    public function status()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success($this->repository->updateStatus(0, $batchId, $status, $remark));
    }

    public function receiptLst()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        return app('json')->success($this->repository->receipts($batchId, 0));
    }

    public function statementGenerate()
    {
        $month = (string)$this->request->param('month', date('Y-m'));
        return app('json')->success($this->repository->generateStatement($month), '对账单已生成');
    }

    public function statementLst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->statementList((int)$page, (int)$limit));
    }

    public function statementDetail()
    {
        $statementId = (int)$this->request->param('statementId', 0);
        return app('json')->success($this->repository->statementDetail($statementId));
    }

    public function statementConfirm()
    {
        $statementId = (int)$this->request->param('statement_id', 0);
        $status = (int)$this->request->param('status', 1);
        return app('json')->success($this->repository->confirmStatement($statementId, $status));
    }
}
