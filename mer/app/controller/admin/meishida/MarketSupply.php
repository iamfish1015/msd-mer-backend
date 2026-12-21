<?php
// +----------------------------------------------------------------------
// | 每食达 P5-2：供应/大宗批发审核（平台 PC）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MarketSupplyRepository;
use crmeb\basic\BaseController;
use think\App;

class MarketSupply extends BaseController
{
    protected $repository;

    public function __construct(App $app, MarketSupplyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        // P1-8：治理页支持温区/可开票/年框筛选（与 C 端六维同口径）
        $where = $this->request->params(['status', 'keyword', 'category_id', 'cold_chain', 'invoice_type', 'framework']);
        return app('json')->success($this->repository->adminList($where, (int)$page, (int)$limit));
    }

    public function detail()
    {
        $supplyId = (int)$this->request->param('supplyId', 0);
        return app('json')->success($this->repository->adminDetail($supplyId));
    }

    public function audit()
    {
        $supplyId = (int)$this->request->param('supply_id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success($this->repository->audit($supplyId, $status, $remark));
    }
}
