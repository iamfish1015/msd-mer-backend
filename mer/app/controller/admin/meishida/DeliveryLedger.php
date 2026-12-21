<?php
// +----------------------------------------------------------------------
// | 每食达 5.3：同城配送台账（平台后台）
// | 路由：/sys/meishida/delivery-ledger/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\DeliveryLedgerRepository;
use crmeb\basic\BaseController;
use think\App;

class DeliveryLedger extends BaseController
{
    protected $repository;

    public function __construct(App $app, DeliveryLedgerRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function batches()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->batches(
            $this->request->params(['start_date', 'end_date', 'status']), $page, $limit
        ));
    }

    public function batchDetail($batchId)
    {
        return app('json')->success($this->repository->batchDetail((int)$batchId));
    }

    public function generate()
    {
        return app('json')->success($this->repository->generate(
            (string)$this->request->param('date', ''),
            (int)$this->request->param('dry_run', 0) === 1
        ));
    }

    public function batchStatus($batchId)
    {
        return app('json')->success($this->repository->updateBatchStatus(
            (int)$batchId,
            (int)$this->request->param('status', 0),
            (string)$this->request->param('remark', '')
        ));
    }

    public function updateBatchOrder($id)
    {
        return app('json')->success($this->repository->updateBatchOrder(
            (int)$id,
            $this->request->params(['waybill_no', 'status', 'exception_type', 'exception_remark'])
        ));
    }

    public function uploadReceipt($id)
    {
        return app('json')->success($this->repository->uploadReceipt(
            (int)$id,
            (array)$this->request->param('images', []),
            (int)$this->request->param('receipt_type', 1),
            (int)$this->request->adminId(),
            (string)$this->request->param('remark', '')
        ));
    }

    public function deleteReceipt($receiptId)
    {
        return app('json')->success($this->repository->deleteReceipt((int)$receiptId));
    }

    public function statements()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->statements(
            $this->request->params(['start_date', 'end_date', 'status']), $page, $limit
        ));
    }

    public function statementDetail($statId)
    {
        return app('json')->success($this->repository->statementDetail((int)$statId));
    }

    public function generateStatements()
    {
        return app('json')->success($this->repository->generateStatements(
            (string)$this->request->param('start_date', ''),
            (string)$this->request->param('end_date', ''),
            (int)$this->request->param('dry_run', 0) === 1
        ));
    }

    public function adjustStatement($statId)
    {
        return app('json')->success($this->repository->adjustStatement(
            (int)$statId,
            (float)$this->request->param('adjust_amount', 0),
            (string)$this->request->param('remark', '')
        ));
    }

    public function confirmStatement($statId)
    {
        return app('json')->success($this->repository->confirmStatement(
            (int)$statId,
            (int)$this->request->adminId(),
            (string)$this->request->param('remark', '')
        ));
    }
}
