<?php
// +----------------------------------------------------------------------
// | 每食达二开：RFQ 采购需求控制器（D-393 规划 / D-395 接口刀）
// | 鉴权：D-393 强制登录后全部接口默认要求登录态；
// |       报价接口额外校验商家员工绑定（eb_meishida_merchant_staff）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\RfqRepository as repository;

class RfqController extends BaseController
{
    protected $repository;

    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 统一登录校验（D-393 强制登录：未登录什么都看不到）
     * 旁路路由不在 UserTokenMiddleware 强制范围内，故在应用层校验；
     * userInfo 兼容数组/对象/缺失三种形态。
     */
    private function loginUid(): int
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) throw new \think\exception\ValidateException('请先登录');
        return $uid;
    }

    /** 发布采购需求 */
    public function create()
    {
        $uid = $this->loginUid();
        $data = $this->request->params([
            'title', 'cate_id', 'market_category_id', 'market_variety_id', 'market_breed_id',
            'spec_desc', 'qty', 'unit', 'cycle', 'expect_date',
            'region_id', 'address', 'origin', 'expect_price_min', 'expect_price_max',
            'cert_require', 'invoice_type', 'sample_flag', 'urgent', 'cold_chain', 'remark', 'is_anonymous', 'deadline', 'quote_visibility'
        ]);
        return app('json')->success(['rfq_id' => $this->repository->create($uid, $data)]);
    }

    /** 采购大厅列表（D-393 强制登录，未登录不可见） */
    public function lst()
    {
        $this->loginUid();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['cate_id', 'keyword', 'cycle', 'urgent', 'market_category_id', 'market_variety_id', 'market_breed_id']);
        return app('json')->success($this->repository->hall($where, $page, $limit));
    }

    /** 需求详情 */
    public function detail($id)
    {
        return app('json')->success($this->repository->detail((int)$id, $this->loginUid()));
    }

    /** 撤销关闭 */
    public function close($id)
    {
        $this->repository->close((int)$id, $this->loginUid());
        return app('json')->success('已关闭');
    }

    /** 商家报价 */
    public function quote()
    {
        $uid = $this->loginUid();
        $merId = $this->repository->merchantIdOf($uid);
        if ($merId <= 0) throw new \think\exception\ValidateException('仅认证商家可报价');
        $data = $this->request->params([
            'rfq_id', 'unit_price', 'moq', 'supply_qty', 'freight',
            'delivery_days', 'pay_type', 'invoice_type', 'valid_until', 'remark'
        ]);
        return app('json')->success(['quote_id' => $this->repository->quote($uid, $merId, $data)]);
    }

    /** 比价列表（买家） */
    public function quotes($id)
    {
        return app('json')->success($this->repository->quotes((int)$id, $this->loginUid()));
    }

    /** 选商 */
    public function choose($id)
    {
        $quoteId = (int)$this->request->param('quote_id', 0);
        if ($quoteId <= 0) throw new \think\exception\ValidateException('缺少报价ID');
        $this->repository->choose((int)$id, $this->loginUid(), $quoteId);
        return app('json')->success('已选商，可生成撮合订单');
    }

    /** 我的需求 */
    public function mine()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->mine($this->loginUid(), $page, $limit));
    }

    // ---------------- D-410 撮合订单（RFQ 转订单） ----------------

    /** 选商后生成撮合订单（买家，幂等） */
    public function toOrder()
    {
        $rfqId = (int)$this->request->param('rfq_id', 0);
        if ($rfqId <= 0) throw new \think\exception\ValidateException('缺少需求单ID');
        $order = app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
            ->toOrder($this->loginUid(), $rfqId);
        return app('json')->success($order);
    }

    /** 撮合订单详情（buyer / 该商家员工；未转单时 order=null） */
    public function orderDetail($id)
    {
        $row = app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
            ->detail($this->loginUid(), (int)$id);
        // 注意：success(null) 会触发 ApiResponseService::make 的 string 形参类型错误，统一包一层
        return app('json')->success(['order' => $row]);
    }

    /** 买家确认金额（待确认 → 待支付） */
    public function orderConfirm()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->confirm($this->loginUid(), $orderId)
        );
    }

    /** 我的撮合订单列表 */
    public function orderMine()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->mine($this->loginUid(), (int)$page, (int)$limit)
        );
    }

    // ---------------- 方案 A：撮合单线下收款确认（货款线下/对公，平台只收服务费） ----------------

    /** 买家提交线下转账凭证（待付款 → 待确认收款） */
    public function orderPayApply()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        $data = $this->request->params(['amount', 'pay_method', 'voucher_no', 'voucher_url', 'paid_time', 'remark']);
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->payApply($this->loginUid(), $orderId, $data)
        );
    }

    /** 卖家/平台确认线下收款（待确认收款 → 已收款·待发货） */
    public function orderPayConfirm()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        $data = $this->request->params(['amount', 'pay_method', 'voucher_no', 'voucher_url', 'paid_time', 'remark']);
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->confirmReceipt($this->loginUid(), $orderId, $data)
        );
    }

    /** 收款确认记录（买家本人 / 该商家员工） */
    public function orderReceipt($id)
    {
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->receipt($this->loginUid(), (int)$id)
        );
    }

    // ---------------- L-18 合同/定金/履约登记（不接真实支付） ----------------

    /** 合同/定金/付款方式登记（买家/供应商员工） */
    public function orderContract()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        $data = $this->request->params(['contract_no', 'contract_status', 'deposit_amount', 'deposit_status', 'pay_method', 'pay_status', 'remark']);
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->contract($this->loginUid(), $orderId, $data)
        );
    }

    /** 履约状态推进 */
    public function orderPerform()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $performStatus = (int)$this->request->param('perform_status', -1);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        if ($performStatus < 0) throw new \think\exception\ValidateException('缺少履约状态');
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->perform($this->loginUid(), $orderId, $performStatus, (string)$this->request->param('remark', ''))
        );
    }

    /** 合同/履约日志 */
    public function orderLog($id)
    {
        return app('json')->success(
            app()->make(\app\common\repositories\meishida\RfqOrderRepository::class)
                ->logs($this->loginUid(), (int)$id)
        );
    }
}
