<?php
// +----------------------------------------------------------------------
// | 每食达二开：站内通知接口（D-452）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantNoticeRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantNoticeController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantNoticeRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function summary()
    {
        return app('json')->success($this->repository->summary((int)$this->request->uid()));
    }

    public function lst()
    {
        $params = $this->request->params(['page', 'limit']);
        return app('json')->success($this->repository->lst((int)$this->request->uid(), $params));
    }

    public function read($id)
    {
        return app('json')->success($this->repository->read((int)$this->request->uid(), (int)$id));
    }

    public function readAll()
    {
        return app('json')->success($this->repository->readAll((int)$this->request->uid()));
    }
}
