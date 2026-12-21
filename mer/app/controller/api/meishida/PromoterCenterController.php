<?php
// +----------------------------------------------------------------------
// | 每食达 P1-4：推广员中心 / 分销员工作台（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\PromoterCenterRepository;
use app\common\services\meishida\MeishidaRoleGuardService;
use crmeb\basic\BaseController;
use think\facade\Db;
use think\App;

class PromoterCenterController extends BaseController
{
    protected $repository;

    public function __construct(App $app, PromoterCenterRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    public function promoterOverview()
    {
        $uid = $this->uid();
        // P1-2：已停用的推广员也要能进来看到「暂停」态，而不是被守卫打成"未开通"招商页
        $exists = Db::name('meishida_promoter')->where('uid', $uid)->count() > 0;
        if (!$exists) {
            if (($deny = app()->make(MeishidaRoleGuardService::class)->deny($uid, 'promoter', '推广员')) !== null) {
                return app('json')->fail('尚未开通推广员工作台', $deny);
            }
        }
        return app('json')->success($this->repository->promoterOverview($uid));
    }

    public function promoterMerchants()
    {
        if (($deny = app()->make(MeishidaRoleGuardService::class)->deny($this->uid(), 'promoter', '推广员')) !== null) {
            return app('json')->fail('尚未开通推广员工作台', $deny);
        }
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->promoterMerchants($this->uid(), (int)$page, (int)$limit));
    }

    public function upgrade()
    {
        return app('json')->success($this->repository->upgrade($this->uid()), '已升级为分销员');
    }

    public function distributorOverview()
    {
        if (($deny = app()->make(MeishidaRoleGuardService::class)->deny($this->uid(), 'distributor', '分销员')) !== null) {
            return app('json')->fail('尚未开通分销员工作台', $deny);
        }
        return app('json')->success($this->repository->distributorOverview($this->uid()));
    }

    public function distributorMerchants()
    {
        if (($deny = app()->make(MeishidaRoleGuardService::class)->deny($this->uid(), 'distributor', '分销员')) !== null) {
            return app('json')->fail('尚未开通分销员工作台', $deny);
        }
        return app('json')->success($this->repository->distributorMerchants($this->uid()));
    }
}
