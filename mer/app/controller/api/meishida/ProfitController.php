<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2：小程序商户端分润（利润流水/汇总/规则只读）
// | 路由前缀：/api/meishida/profit/*
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use app\common\repositories\meishida\ProfitLineAuth;
use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\repositories\meishida\RoleIncomeRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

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

    /**
     * 2026-12-25 我的页「待结算/分润」摘要（统一口径，只读本人）
     * 口径：
     *   分销员/职人：收益工作台可提现余额（已入账未提现） + 待结算职人佣金（order_profit.status=1 的 distributor_fee）
     *   供货方（店主，或具备 profit.view 权限码的员工，fail-closed）：分润账单待结算品牌毛利（order_profit.status=1 的 merchant_gross）
     *   合计 = 以上之和；link 按身份给出默认落页（供货方→分润账单；分销员/职人→收益明细；其他→收益工作台流水）
     * 测试单（is_test=1）与已冲正（status=3）不计。
     */
    public function settleSummary()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');

        $withdrawable = 0.0;
        try {
            $mine = app()->make(RoleIncomeRepository::class)->mine($uid, 1, 1);
            $withdrawable = max(0.0, (float)($mine['withdrawable'] ?? 0));
        } catch (\Throwable $e) {
        }

        $distPending = 0.0;
        try {
            $distPending = max(0.0, (float)Db::name('meishida_order_profit')
                ->where('distributor_uid', $uid)->where('status', 1)->where('is_test', 0)
                ->sum('distributor_fee'));
        } catch (\Throwable $e) {
        }

        $merPending = null;
        $merId = 0;
        try {
            $staff = app()->make(MerchantProductRepository::class)
                ->scopedStaffRow($uid, (int)$this->request->param('mer_id', 0), false);
            $merId = (int)($staff['mer_id'] ?? 0);
            if ($merId > 0) {
                $can = (int)($staff['role'] ?? 0) === 1;
                if (!$can) {
                    $ctx = ProfitLineAuth::normalizeMerchant([
                        'mer_id' => $merId,
                        'uid' => $uid,
                        'admin_id' => $uid,
                        'account' => 'uid' . $uid,
                        'name' => 'uid' . $uid,
                        'level' => 1,
                        'source' => 'miniapp',
                    ]);
                    $can = ProfitLineAuth::merchantCan($ctx, 'view');
                }
                if ($can) {
                    $merPending = max(0.0, (float)Db::name('meishida_order_profit')
                        ->where('mer_id', $merId)->where('status', 1)->where('is_test', 0)
                        ->sum('merchant_gross'));
                }
            }
        } catch (\Throwable $e) {
        }

        $distOpened = false;
        try {
            $distOpened = Db::name('meishida_role_binding')->where('uid', $uid)
                ->whereIn('role_key', ['salesman', 'distributor'])
                ->where('status', 1)->where('is_del', 0)->count() > 0;
        } catch (\Throwable $e) {
        }

        $distTotal = round($withdrawable + $distPending, 2);
        $merTotal = $merPending === null ? 0.0 : round($merPending, 2);
        $total = round($distTotal + $merTotal, 2);

        if ($merPending !== null) {
            $link = '/pages/meishida-merchant/merchant-profit-bill';
            $linkText = '分润账单 ›';
        } elseif ($distOpened || $distTotal > 0) {
            $link = '/pages/meishida-merchant/merchant-distributor-profit';
            $linkText = '收益明细 ›';
        } else {
            $link = '/pages/meishida-distribution/role-workbench?tab=flows';
            $linkText = '收益明细 ›';
        }

        $fmt = static function ($v) {
            return number_format(round((float)$v, 2), 2, '.', '');
        };

        return app('json')->success([
            'amount_cents' => (int)round($total * 100),
            'amount' => $fmt($total),
            'link' => $link,
            'link_text' => $linkText,
            'components' => [
                'role_withdrawable' => ['amount' => $fmt($withdrawable)],
                'distributor_pending' => ['amount' => $fmt($distPending)],
                'merchant_pending' => $merPending === null ? null : ['amount' => $fmt($merTotal), 'mer_id' => $merId],
            ],
        ]);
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
