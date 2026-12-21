<?php
// +----------------------------------------------------------------------
// | 每食达：支付对账（平台后台）
// | 路由：/sys/meishida/pay-recon/{batches,diffs}
// | 数据：eb_meishida_pay_recon_batch / eb_meishida_pay_recon_diff（DDL 未部署时返回空 + note）
// | 只读接口：对账写入由 CLI msd:pay-recon 完成，后台只做展示/筛选，避免误触发资金核对
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaPayReconRepository;
use crmeb\basic\BaseController;
use think\App;

class PayRecon extends BaseController
{
    /** @var MeishidaPayReconRepository */
    protected $repository;

    public function __construct(App $app, MeishidaPayReconRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 对账批次列表（默认按账单日倒序；可按日期区间/状态/来源筛选） */
    public function batches()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->batchList(
            $this->request->params(['start_date', 'end_date', 'status', 'source']),
            $page,
            $limit
        ));
    }

    /** 对账差异列表（默认按 待处理优先 + 新差异在前；可按批次/账单日/类型/处理状态/单号筛选） */
    public function diffs()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->diffList(
            $this->request->params(['batch_id', 'bill_date', 'status', 'diff_type', 'keyword']),
            $page,
            $limit
        ));
    }
}
