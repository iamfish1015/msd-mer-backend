<?php
// +----------------------------------------------------------------------
// | 每食达 P3-1：邮政同城到团批次（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\GroupDeliveryRepository;
use crmeb\basic\BaseController;
use think\App;

class GroupDeliveryController extends BaseController
{
    protected $repository;

    public function __construct(App $app, GroupDeliveryRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    public function lst()
    {
        return app('json')->success($this->repository->leaderList($this->uid()));
    }

    public function detail()
    {
        $batchId = (int)$this->request->param('batchId', 0);
        return app('json')->success($this->repository->detail($batchId, $this->uid()));
    }

    public function generate()
    {
        $date = (string)$this->request->param('date', date('Y-m-d'));
        return app('json')->success($this->repository->generate($date), '批次已生成');
    }

    public function status()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success($this->repository->updateStatus($this->uid(), $batchId, $status, $remark));
    }

    public function receiptLst()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        return app('json')->success($this->repository->receipts($batchId, $this->uid()));
    }

    public function receiptSave()
    {
        $batchId = (int)$this->request->param('batch_id', 0);
        $data = $this->request->params(['type', 'images', 'signer', 'remark']);
        return app('json')->success($this->repository->saveReceipt($batchId, $this->uid(), $data), '回单已上传');
    }
}
