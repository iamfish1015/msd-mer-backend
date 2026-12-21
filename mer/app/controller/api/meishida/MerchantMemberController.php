<?php
// +----------------------------------------------------------------------
// | 每食达二开：G8 商家会员（0 元开通，D-527）
// | 路由：/api/meishida/merchant/member/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaMemberRepository;
use app\common\repositories\meishida\MerchantProductRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantMemberController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaMemberRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function merId(): int
    {
        // F-2（2026-12-20）：商户上下文 fail-closed 解析（显式 mer_id > 唯一绑定 > 唯一店主店 > 400 歧义）。
        // 原 staff($uid,0) 对多店账号取 id 最小行 → 会员状态/计费口径串到别家店。
        return (int)app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0))['mer_id'];
    }

    public function status()
    {
        $status = $this->repository->status((int)$this->request->uid());
        $status['mer_id'] = $this->merId();
        return app('json')->success($status);
    }

    public function join()
    {
        // F-2：计费入口必须落到正确的店；mer_id 显式透传给仓库（仓库内再按 scoped 解析 + 店主校验）
        return app('json')->success($this->repository->joinMerchant(
            (int)$this->request->uid(),
            (int)$this->request->param('mer_id', 0)
        ), '开通成功');
    }
}
