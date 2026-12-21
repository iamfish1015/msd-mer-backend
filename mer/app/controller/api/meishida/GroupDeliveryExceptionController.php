<?php
// +----------------------------------------------------------------------
// | 每食达 P3-3：配送异常/丢件（小程序：团长上报/查看）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\GroupDeliveryExceptionRepository;
use crmeb\basic\BaseController;
use think\App;

class GroupDeliveryExceptionController extends BaseController
{
    protected $repository;

    public function __construct(App $app, GroupDeliveryExceptionRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function report()
    {
        $data = $this->request->params(['batch_id', 'group_order_id', 'type', 'description', 'images', 'remark']);
        return app('json')->success($this->repository->report((int)$this->request->uid(), $data, 'leader'), '已提交，平台客服 24h 内响应');
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->lst((int)$this->request->uid(), (int)$page, (int)$limit));
    }

    public function detail()
    {
        $exceptionId = (int)$this->request->param('exceptionId', 0);
        return app('json')->success($this->repository->detail($exceptionId, (int)$this->request->uid()));
    }
}
