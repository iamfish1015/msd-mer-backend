<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2：小程序商户端分润（利润流水/汇总/规则只读）
// | 路由前缀：/api/meishida/profit/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\repositories\meishida\RoleIncomeRepository;
use crmeb\basic\BaseController;
use think\App;

class ProfitController extends BaseController
{
    protected $calcRepo;
    protected $ruleRepo;

    public function __construct(App $app, ProfitCalcRepository $calcRepo, ProfitRuleRepository $ruleRepo)
    {
        parent::__construct($app);
        $this->calcRepo = $calcRepo;
        $this->ruleRepo = $ruleRepo;
    }

    private function merId(): int
    {
        $uid = (int)$this->request->uid();
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        $staff = app()->make(MerchantProductRepository::class)
            ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), false);
        return (int)($staff['mer_id'] ?? 0);
    }

    /** 利润汇总 */
    public function summary()
    {
        $merId = $this->merId();
        if ($merId <= 0) return app('json')->fail('未绑定品牌');
        return app('json')->success($this->calcRepo->summary($merId, (string)$this->request->param('month', '')));
    }

    /** 利润流水 */
    public function orders()
    {
        $merId = $this->merId();
        if ($merId <= 0) return app('json')->fail('未绑定品牌');
        return app('json')->success($this->calcRepo->listByMer(
            $merId,
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20),
            (string)$this->request->param('month', '')
        ));
    }

    /** 我的角色分润收益（账户 + 流水；不含推广奖励） */
    public function mine()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        return app('json')->success(app()->make(RoleIncomeRepository::class)->mine(
            $uid,
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20)
        ));
    }

    /** 当前生效规则（只读） */
    public function rule()
    {
        $merId = $this->merId();
        if ($merId <= 0) return app('json')->fail('未绑定品牌');
        $rule = $this->ruleRepo->resolve($merId);
        return app('json')->success($rule);
    }
}
