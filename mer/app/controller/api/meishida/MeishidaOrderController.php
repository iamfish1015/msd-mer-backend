<?php
// +----------------------------------------------------------------------
// | 每食达二开：担保交易两段式控制器（D-403）
// | 鉴权：UserTokenMiddleware 强制登录（D-393）；
// |       卖家侧额外校验商家员工绑定（eb_meishida_merchant_staff）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MeishidaOrderRepository as repository;

class MeishidaOrderController extends BaseController
{
    protected $repository;

    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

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

    private function loginMerchantId(): int
    {
        // F-2（2026-12-20）：商户上下文改为 fail-closed 解析（显式 mer_id > 唯一绑定 > 唯一店主店 > 400 歧义）。
        // 原实现 value('mer_id') 直取第一行 → 多店账号（uid18：mer43 店主 + mer46 员工）恒取 mer46，商家订单列表串店。
        return (int)app()->make(\app\common\repositories\meishida\MerchantProductRepository::class)
            ->scopedStaffRow($this->loginUid(), (int)$this->request->param('mer_id', 0))['mer_id'];
    }

    /** 商家待定价订单列表 */
    public function sellerPending()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->sellerPending($this->loginMerchantId(), (int)$page, (int)$limit));
    }

    /**
     * 商家订单只读列表（2026-12-14）
     * 口径：本店已支付订单；filter=all|ship|city，ship=待发货(status 0)，city=同城单(order_type=2)
     * 只读：不返回任何商户发货/改价动作，同城单由平台统一履约。
     */
    public function sellerList()
    {
        [$page, $limit] = $this->getPage();
        $filter = (string)$this->request->param('filter', 'all');
        return app('json')->success($this->repository->sellerOrders($this->loginMerchantId(), $filter, (int)$page, (int)$limit));
    }

    /** 商家定价：运费 + 附加费 + 说明 */
    public function sellerQuote()
    {
        // F-2（2026-12-20）：不再用 staff($uid, 0, 'order_write') 猜店判权；
        // 归属与权限统一在仓库内以「订单自身 mer_id」为权威校验（见 MeishidaOrderRepository::sellerQuote）。
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        $res = $this->repository->sellerQuote(
            $this->loginUid(),
            $orderId,
            $this->request->param('freight', 0),
            $this->request->param('extra_fee', 0),
            (string)$this->request->param('remark', '')
        );
        return app('json')->success($res);
    }

    /** 买家确认卖家调整后的金额 */
    public function buyerConfirm()
    {
        $groupId = (int)$this->request->param('group_order_id', 0);
        if ($groupId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        return app('json')->success($this->repository->buyerConfirm($this->loginUid(), $groupId));
    }

    /** 买家待确认订单数（两段式阶段 1/2），用于「我的」页角标 */
    public function buyerPendingCount()
    {
        $count = (int)\think\facade\Db::name('store_group_order')
            ->where('uid', $this->loginUid())
            ->where('paid', 0)
            ->where('is_del', 0)
            ->whereIn('msd_trade_stage', [1, 2])
            ->count();
        return app('json')->success(['count' => $count]);
    }

    /** 订单阶段摘要（买家/卖家均可查；F-1 起仓库内做归属校验：非本人订单且非该单商户员工 → 与「不存在」同口径拒绝） */
    public function stage($id)
    {
        return app('json')->success($this->repository->stageInfoFor((int)$id, $this->loginUid()));
    }

    /**
     * 买家取消订单：仅未支付（paid=0 且 status=0）允许；
     * 取消态走 CRMEB 口径 is_del=1，写 eb_store_order_status 流水、释放库存、退回积分/优惠券/金币。
     */
    public function cancel()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        return app('json')->success('取消成功', $this->repository->buyerCancel($this->loginUid(), $orderId));
    }

    /**
     * 买家删除订单：仅终态（已完成/已取消/已退款/尾款超时）允许，逻辑删除 is_del=1。
     */
    public function delete()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) throw new \think\exception\ValidateException('缺少订单ID');
        return app('json')->success('删除成功', $this->repository->buyerDelete($this->loginUid(), $orderId));
    }
}
