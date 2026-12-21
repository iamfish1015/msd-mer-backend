<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户 VIP/卖点控制器（D-396 接口刀）
// | 鉴权：全部走 UserTokenMiddleware 强制登录（D-393）；
// |       vip / save 额外校验商家员工绑定（eb_meishida_merchant_staff）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MerchantExtRepository as repository;

class MerchantController extends BaseController
{
    protected $repository;

    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 统一登录校验（D-393 强制登录；userInfo 兼容数组/对象/缺失三种形态）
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

    /** 商家绑定校验（报价/卖点等商家侧动作） */
    private function loginMerchantId(): int
    {
        // scope-batch（2026-12-20）：显式 mer_id 优先，其余走 fail-closed 解析（不再取第一条绑定）
        $merId = $this->repository->merchantIdOf($this->loginUid(), (int)$this->request->param('mer_id', 0));
        if ($merId <= 0) throw new \think\exception\ValidateException('仅认证商家可操作');
        return $merId;
    }

    /** 我的认证/VIP 状态（商家端） */
    public function vip()
    {
        $uid = $this->loginUid();
        $merIdHint = (int)$this->request->param('mer_id', 0);
        $merId = $this->repository->merchantIdOf($uid, $merIdHint);
        if ($merId <= 0) throw new \think\exception\ValidateException('仅认证商户可操作');
        $info = $this->repository->info($merId);
        $info['mer_id'] = $merId;
        // D-778：「我的店铺」入口展示店名
        $info['mer_name'] = $this->repository->nameOf($merId);
        $info['selling_point_limit'] = $this->repository->limitOf($merId);
        // D-566：1=商户管理员 2=业务员（只读）；D-784：员工分组成员，用于前端按权限展示入口
        // scope-batch（2026-12-20）：角色/分组随已解析商户取值，不再由 staffRoleOf()/staff() 各自猜店
        $staffRow = app()->make(\app\common\repositories\meishida\MerchantProductRepository::class)
            ->scopedStaffRow($uid, $merIdHint, false);
        $info['staff_role'] = (int)($staffRow['role'] ?? 0);
        $info['staff_group'] = (string)($staffRow['group_type'] ?? '');
        // D-782：店铺资料驳回未读数（「我的店铺」红点）
        $info['profile_reject_unread'] = app()->make(\app\common\repositories\meishida\MerchantProfileRepository::class)->rejectUnread($merId);
        return app('json')->success($info);
    }

    /** 卖点词库 + 当前已选（登录即可读词库，已选随商家绑定） */
    public function sellingPoints()
    {
        $uid = $this->loginUid();
        $merId = $this->repository->merchantIdOf($uid, (int)$this->request->param('mer_id', 0));
        return app('json')->success([
            'preset' => $this->repository->preset(),
            'selected' => $merId > 0 ? $this->repository->pointsOf($merId) : [],
            'limit' => $merId > 0 ? $this->repository->limitOf($merId) : 4,
        ]);
    }

    /** 保存店铺卖点（商家端；replace 语义，空数组=清空） */
    public function savePoints()
    {
        $merId = $this->loginMerchantId();
        $keywords = $this->request->param('keywords', null);
        if (!is_array($keywords)) throw new \think\exception\ValidateException('keywords 必须为数组');
        return app('json')->success($this->repository->savePoints($merId, $keywords));
    }
}
