<?php
// +----------------------------------------------------------------------
// | 每食达：平台售后审核（P0-① 售后退款闭环 + C1 平台售后审核页）
// +----------------------------------------------------------------------
// | 路由：/sys/meishida/after-sale/{lst,summary,detail/:id,audit,retry-refund}
// | 背景：售后「同意」原只改 eb_meishida_after_sale.status=2，不发起退款，
// |       与退款单/微信退款无关联（买家看到已同意却收不到钱）。
// | 现在：审核同意 → AfterSaleRepository::auditByPlatform → B2bRefundService::
// |       initiateRefund 发起微信退款（本地退款单落库 + 通知回写 + 分润冲销）；
// |       退款失败写告警并可在本页「重试退款」。
// | 权限：AdminTokenMiddleware + AdminAuthMiddleware（_auth=true）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\AfterSaleRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class AfterSale extends BaseController
{
    /** @var AfterSaleRepository */
    protected $repository;

    public function __construct(App $app, AfterSaleRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function filters(): array
    {
        return $this->request->params(['status', 'refund_status', 'keyword', 'mer_id']);
    }

    /** 售后单列表（状态/退款状态/关键字筛选） */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->platformList($this->filters(), $page, $limit));
    }

    /** 状态计数（待审核 / 已同意 / 退款中 / 退款失败 / 已退款） */
    public function summary()
    {
        return app('json')->success($this->repository->platformSummary($this->filters()));
    }

    /** 单条详情（含关联退款单进度 + 商品行） */
    public function detail($id)
    {
        try {
            return app('json')->success($this->repository->platformDetail((int)$id));
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /**
     * 审核：同意（发起退款）/ 拒绝（原因必填）
     * POST 参数：id, agree(1/0), approved_amount(可空=按申请金额), reply
     */
    public function audit()
    {
        $id = (int)$this->request->param('id', 0);
        $agree = (int)$this->request->param('agree', 0) === 1;
        $approvedAmount = $this->request->param('approved_amount', '');
        $reply = (string)$this->request->param('reply', '');
        try {
            $detail = $this->repository->auditByPlatform(
                (int)$this->request->adminId(),
                $id,
                $agree,
                $approvedAmount,
                $reply
            );
            return app('json')->success($agree ? '已同意并发起退款' : '已拒绝', $detail);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 退款失败重试（仅「已同意 + 退款失败」的售后单） */
    public function retryRefund()
    {
        $id = (int)$this->request->param('id', 0);
        try {
            $detail = $this->repository->retryRefund($id, (int)$this->request->adminId());
            return app('json')->success('退款重试已提交', $detail);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }
}
