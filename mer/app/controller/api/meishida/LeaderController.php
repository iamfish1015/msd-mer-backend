<?php
// +----------------------------------------------------------------------
// | 每食达 P2-1：团长中心（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\LeaderRepository;
use app\common\services\meishida\MeishidaRoleGuardService;
use crmeb\basic\BaseController;
use think\App;

class LeaderController extends BaseController
{
    protected $repository;

    public function __construct(App $app, LeaderRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    public function my()
    {
        return app('json')->success($this->repository->my($this->uid()));
    }

    public function apply()
    {
        $data = $this->request->params([
            'leader_type', 'phone', 'real_name', 'wechat', 'region', 'company', 'remark',
            'years', 'monthly_gmv', 'team_size', 'advantages', 'expectation',
            'brand_count', 'warehouse_area', 'channel_types',
            'group_count', 'member_count', 'community_count', 'operating_months', 'coverage_area',
        ]);
        return app('json')->success($this->repository->apply($this->uid(), $data), '申请已提交');
    }

    public function setSub()
    {
        if (($deny = app()->make(MeishidaRoleGuardService::class)->deny($this->uid(), 'leader', '团长')) !== null) {
            return app('json')->fail('尚未开通团长工作台', $deny);
        }
        $data = $this->request->params([
            'uid', 'phone', 'leader_type', 'region_name', 'community_name', 'pickup_address',
        ]);
        return app('json')->success($this->repository->setSub($this->uid(), $data), '二级团长已设置，待平台备案');
    }

    public function team()
    {
        if (($deny = app()->make(MeishidaRoleGuardService::class)->deny($this->uid(), 'leader', '团长')) !== null) {
            return app('json')->fail('尚未开通团长工作台', $deny);
        }
        return app('json')->success($this->repository->team($this->uid()));
    }
}

