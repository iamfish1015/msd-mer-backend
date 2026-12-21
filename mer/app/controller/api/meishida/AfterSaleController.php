<?php
// +----------------------------------------------------------------------
// | 每食达二开：售后理赔控制器（D-406）
// | 鉴权：UserTokenMiddleware 强制登录；商家侧校验 staff 绑定。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\AfterSaleRepository as repository;

class AfterSaleController extends BaseController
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
        // 原实现 value('mer_id') 直取第一行 → 多店账号（uid18 同时绑 mer43/mer46）恒取 id 最小行 mer46，售后待审列表串店。
        return (int)app()->make(\app\common\repositories\meishida\MerchantProductRepository::class)
            ->scopedStaffRow($this->loginUid(), (int)$this->request->param('mer_id', 0))['mer_id'];
    }

    /** D-784 售后写操作需客服分组权限（管理员直通） */
    private function assertAfterSaleWrite(): array
    {
        // F-2：写入口同样按 scoped 解析（原来 staff($uid,0,'aftersale_write') 会拿别家店判权）
        return app()->make(\app\common\repositories\meishida\MerchantProductRepository::class)
            ->scopedStaffRow($this->loginUid(), (int)$this->request->param('mer_id', 0), 'aftersale_write');
    }

    /** 买家申请理赔 */
    public function apply()
    {
        $data = $this->request->params([
            'order_id', 'order_product_id', 'type', 'qty', 'amount', 'images', 'reason',
        ]);
        $id = $this->repository->apply($this->loginUid(), $data);
        return app('json')->success(['id' => $id]);
    }

    /** 我的理赔单 */
    public function mine()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->mine($this->loginUid(), (int)$page, (int)$limit));
    }

    /** 商家理赔待审列表 */
    public function sellerPending()
    {
        [$page, $limit] = $this->getPage();
        $status = (int)$this->request->param('status', 1);
        return app('json')->success($this->repository->sellerPending($this->loginMerchantId(), (int)$page, (int)$limit, $status));
    }

    /** 商家审核 */
    public function audit()
    {
        $this->assertAfterSaleWrite();
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) throw new \think\exception\ValidateException('缺少理赔单ID');
        $agree = (int)$this->request->param('agree', 0) === 1;
        // F-2：仓库内改为「按理赔单自身 mer_id 判权」，controller 不再传入猜出来的店
        return app('json')->success($this->repository->audit(
            $this->loginUid(),
            $id,
            $agree,
            $this->request->param('approved_amount', null),
            (string)$this->request->param('reply', '')
        ));
    }

    /** 买家撤销 */
    public function cancel()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) throw new \think\exception\ValidateException('缺少理赔单ID');
        $this->repository->cancel($this->loginUid(), $id);
        return app('json')->success('已撤销');
    }
}
