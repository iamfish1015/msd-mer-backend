<?php
// +----------------------------------------------------------------------
// | 每食达 P1：服务商/团长入驻申请（小程序）
// | 路由：/api/meishida/role-apply/my|submit
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\RoleApplyRepository;
use crmeb\basic\BaseController;
use think\App;

class RoleApplyController extends BaseController
{
    protected $repository;

    public function __construct(App $app, RoleApplyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function my()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        return app('json')->success($this->repository->my($uid));
    }

    public function submit()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        return app('json')->success('申请已提交，等待平台审核', $this->repository->submit(
            $uid,
            $this->request->params([
                'role_key', 'real_name', 'phone', 'wechat', 'region', 'company', 'remark',
                'years', 'monthly_gmv', 'team_size', 'advantages', 'expectation',
                'brand_count', 'warehouse_area', 'channel_types',
                'group_count', 'member_count', 'community_count', 'operating_months', 'coverage_area',
            ])
        ));
    }
}
