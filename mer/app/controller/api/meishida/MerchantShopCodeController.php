<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码（商户端 API / 小程序商户端）
// | 路由（均需买家登录 token，商户身份由商户员工绑定解析）：
// |   GET  api/meishida/merchant/shop-code            我的店铺码（码值 + 小程序码 + 绑定统计）
// |   POST api/meishida/merchant/shop-code/regenerate 重新生成（仅商户管理员 role=1）
// |   GET  api/meishida/merchant/shop-bind/buyers     已绑定买家列表
// | 口径：商户端不可自助解绑；解绑只能走平台（原因 + 双人复核 + 审计）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\ProfitShopBindRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class MerchantShopCodeController extends BaseController
{
    protected $repository;

    public function __construct(App $app, ProfitShopBindRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 我的店铺码 */
    public function code()
    {
        $staff = $this->staff();
        return app('json')->success($this->repository->merchantCodeInfo(
            (int)$staff['mer_id'],
            (int)$this->request->param('with_qr', 1) === 1
        ));
    }

    /** 重新生成店铺码（商户管理员） */
    public function regenerate()
    {
        $staff = $this->staff(true);
        $res = $this->repository->regenerateShopCode(
            (int)$staff['mer_id'],
            'miniapp_merchant',
            (int)$this->request->uid()
        );
        return app('json')->success($res, '已重新生成店铺码（旧码立即失效）');
    }

    /** 已绑定买家列表 */
    public function buyers()
    {
        $staff = $this->staff();
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['state', 'keyword']);
        return app('json')->success($this->repository->merchantBoundBuyers(
            (int)$staff['mer_id'],
            $where,
            (int)$page,
            (int)$limit
        ));
    }

    /**
     * 商户员工身份解析；$needAdmin=true 时仅商户管理员（role=1）可操作
     */
    private function staff(bool $needAdmin = false): array
    {
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), $needAdmin);
        if ($needAdmin && (int)$staff['role'] !== 1) {
            throw new ValidateException('仅商户管理员可重新生成店铺码');
        }
        return $staff;
    }
}
