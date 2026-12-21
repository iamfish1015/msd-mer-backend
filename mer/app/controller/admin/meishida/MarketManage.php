<?php
// +----------------------------------------------------------------------
// | 每食达 P5-4：采购大厅平台管理
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MarketAdminRepository;
use app\common\repositories\meishida\MarketCategoryRepository;
use app\common\repositories\meishida\QuickEntryRepository;
use crmeb\basic\BaseController;
use think\App;

class MarketManage extends BaseController
{
    protected $repository;
    protected $category;

    public function __construct(App $app, MarketAdminRepository $repository, MarketCategoryRepository $category)
    {
        parent::__construct($app);
        $this->repository = $repository;
        $this->category = $category;
    }

    public function categoryTree()
    {
        return app('json')->success(['list' => $this->category->adminTree()]);
    }

    public function categorySave()
    {
        $data = $this->request->params(['category_id', 'pid', 'name', 'alias', 'synonyms', 'icon', 'spec_template_json', 'sort', 'status']);
        return app('json')->success($this->category->save($data));
    }

    public function categoryStatus()
    {
        $id = (int)$this->request->param('category_id', 0);
        $status = (int)$this->request->param('status', 0);
        $this->category->setStatus($id, $status);
        return app('json')->success('已更新');
    }

    public function categoryRemove()
    {
        $id = (int)$this->request->param('category_id', 0);
        $this->category->remove($id);
        return app('json')->success('已删除');
    }

    public function rfqLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword', 'market_category_id']);
        return app('json')->success($this->repository->rfqList($where, (int)$page, (int)$limit));
    }

    public function rfqDetail()
    {
        $rfqId = (int)$this->request->param('rfqId', 0);
        return app('json')->success($this->repository->rfqDetail($rfqId));
    }

    public function rfqAudit()
    {
        $rfqId = (int)$this->request->param('rfq_id', 0);
        $status = (int)$this->request->param('status', 0);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success($this->repository->rfqAudit($rfqId, $status, $remark, 0));
    }

    public function quoteLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['rfq_id', 'keyword', 'mer_id', 'abnormal']);
        return app('json')->success($this->repository->quoteList($where, (int)$page, (int)$limit));
    }

    public function board()
    {
        return app('json')->success($this->repository->board());
    }

    // ---------------- L-23 报价风控 ----------------

    public function quoteBlacklist()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword']);
        return app('json')->success($this->repository->quoteBlacklist($where, (int)$page, (int)$limit));
    }

    public function quoteBlacklistSave()
    {
        $data = $this->request->params(['mer_id', 'reason', 'status']);
        return app('json')->success($this->repository->quoteBlacklistSave($data, (int)$this->request->adminId()));
    }

    public function quoteRisk()
    {
        $data = $this->request->params(['quote_id', 'risk_flag', 'risk_remark']);
        return app('json')->success($this->repository->quoteRisk($data, (int)$this->request->adminId()));
    }

    // ---------------- L-18 撮合订单台账 ----------------

    public function orderLst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'perform_status', 'pay_status', 'contract_status']);
        return app('json')->success($this->repository->orderList($where, (int)$page, (int)$limit));
    }

    public function orderDetail()
    {
        $orderId = (int)$this->request->param('id', 0);
        return app('json')->success($this->repository->orderDetail($orderId));
    }

    public function orderContract()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $data = $this->request->params(['contract_no', 'contract_status', 'deposit_amount', 'deposit_status', 'pay_method', 'pay_status', 'remark']);
        return app('json')->success($this->repository->orderContract($orderId, $data, (int)$this->request->adminId()));
    }

    public function orderPerform()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $performStatus = (int)$this->request->param('perform_status', -1);
        if ($performStatus < 0) return app('json')->fail('缺少履约状态');
        return app('json')->success($this->repository->orderPerform($orderId, $performStatus, (string)$this->request->param('remark', ''), (int)$this->request->adminId()));
    }

    /** 平台确认线下收款（方案 A：货款线下/对公，平台只收服务费） */
    public function orderPayConfirm()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) return app('json')->fail('缺少订单ID');
        $data = $this->request->params(['amount', 'pay_method', 'voucher_no', 'voucher_url', 'paid_time', 'remark']);
        return app('json')->success($this->repository->orderPayConfirm($orderId, $data, (int)$this->request->adminId()));
    }

    // D-3 角色快捷入口配置
    public function quickEntryLst()
    {
        $repo = app()->make(QuickEntryRepository::class);
        return app('json')->success($repo->adminList($this->request->params(['page', 'limit', 'role_key', 'keyword'])));
    }

    public function quickEntrySave()
    {
        $repo = app()->make(QuickEntryRepository::class);
        $id = (int)$this->request->param('id', 0);
        return app('json')->success($repo->save($this->request->params([
            'role_key', 'title', 'icon_key', 'url', 'action', 'sort', 'status'
        ]), $id), '已保存');
    }

    public function quickEntryToggle()
    {
        $repo = app()->make(QuickEntryRepository::class);
        $repo->toggle((int)$this->request->param('id', 0), (int)$this->request->param('status', 0));
        return app('json')->success('已更新');
    }

    public function quickEntryRemove()
    {
        $repo = app()->make(QuickEntryRepository::class);
        $repo->remove((int)$this->request->param('id', 0));
        return app('json')->success('已删除');
    }
}
