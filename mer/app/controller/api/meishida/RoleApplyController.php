<?php
// +----------------------------------------------------------------------
// | 每食达 P1：服务商/团长入驻申请（小程序）
// | 路由：/api/meishida/role-apply/my|submit
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\RoleApplyRepository;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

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
        $data = $this->repository->my($uid);
        // 2026-12-25：收益工作台「身份驱动渲染」用（仅返回本人身份标记，不含金额/平台口径）
        $data['flags'] = $this->identityFlags($uid);
        return app('json')->success($data);
    }

    /** 本人身份标记：是否已开通分销员/职人、分销员申请状态、是否开通推广员 */
    private function identityFlags(int $uid): array
    {
        $out = [
            'distributor_opened' => false,
            'distributor_apply_status' => -1,
            'distributor_apply_status_text' => '未申请',
            'promoter_opened' => false,
        ];
        try {
            $out['distributor_opened'] = Db::name('meishida_role_binding')->where('uid', $uid)
                ->whereIn('role_key', ['salesman', 'distributor'])
                ->where('status', 1)->where('is_del', 0)->count() > 0;
        } catch (\Throwable $e) {
        }
        try {
            $apply = Db::name('meishida_distributor_apply')->where('uid', $uid)
                ->order('id desc')->field('status')->find();
            if ($apply) {
                $status = (int)$apply['status'];
                $out['distributor_apply_status'] = $status;
                $out['distributor_apply_status_text'] = [0 => '审核中', 1 => '已通过', 2 => '已驳回'][$status] ?? '未知';
            }
        } catch (\Throwable $e) {
        }
        try {
            $out['promoter_opened'] = Db::name('meishida_promoter')->where('uid', $uid)
                ->where('status', 1)->count() > 0;
        } catch (\Throwable $e) {
        }
        return $out;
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
