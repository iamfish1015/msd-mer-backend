<?php
// +----------------------------------------------------------------------
// | 每食达二开：区域合伙人接口（D-785）
// | 合伙人：mine / workbench；平台：lst / assign / remove（审核员白名单）
// | 2026-12-12 角色8修复：补 C 端自助申请（province/city，走统一审核台）与帮录商户（初审提交）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantReviewRepository;
use app\common\repositories\meishida\RegionPartnerRepository;
use app\common\repositories\meishida\RoleApplyRepository;
use crmeb\basic\BaseController;
use think\App;

class RegionPartnerController extends BaseController
{
    protected $repository;

    public function __construct(App $app, RegionPartnerRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    private function assertReviewer(): void
    {
        app()->make(MerchantReviewRepository::class)->assertReviewer($this->uid());
    }

    /** 我是否是区域合伙人（我的页入口） */
    public function mine()
    {
        return app('json')->success($this->repository->mine($this->uid()));
    }

    /**
     * C 端：区域合伙人自助申请（省/市）
     * 复用 eb_meishida_role_apply（role_key=province/city），后台「入驻审核」统一台审核；
     * 通过后台确认后写 region_partner + role_binding(province/city)。
     */
    public function apply()
    {
        $level = (string)$this->request->param('level', 'city');
        if (!in_array($level, ['province', 'city'], true)) {
            return app('json')->fail('请选择申请省合伙人或城市合伙人');
        }
        $data = $this->request->params(['real_name', 'phone', 'region', 'city_names', 'company', 'remark', 'advantages']);
        $data['role_key'] = $level;
        // 省合伙人的下辖城市复用 coverage_area 字段存储（逗号分隔）
        $data['coverage_area'] = (string)($data['city_names'] ?? '');
        return app('json')->success('申请已提交，等待平台审核', app()->make(RoleApplyRepository::class)->submit($this->uid(), $data));
    }

    /** C 端：合伙人帮录商户（初审提交） */
    public function merchantApplySave()
    {
        return app('json')->success('已提交平台审核', $this->repository->merchantApplySave(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            $this->request->params(['mer_name', 'contact_name', 'phone', 'mer_city', 'address', 'category_id', 'remark'])
        ));
    }

    /** C 端：我帮录的商户（含审核状态） */
    public function merchantApplies()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->merchantApplies(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            (int)$page,
            (int)$limit
        ));
    }

    /** 区域工作台 */
    public function workbench()
    {
        return app('json')->success($this->repository->workbench(
            $this->uid(),
            (int)$this->request->param('partner_id', 0)
        ));
    }

    /** 辖区团队：服务商/团长/推广员/分销员 */
    public function team()
    {
        return app('json')->success($this->repository->teamByUid(
            $this->uid(),
            (int)$this->request->param('partner_id', 0)
        ));
    }

    /** 区域商户列表 */
    public function merchants()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->merchants(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            (int)$page,
            (int)$limit
        ));
    }

    /** 区域订单列表 */
    public function orders()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->orders(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            (int)$page,
            (int)$limit,
            (string)$this->request->param('month', '')
        ));
    }

    /** 服务费对账单 */
    public function bills()
    {
        return app('json')->success($this->repository->billsByUid(
            $this->uid(),
            (int)$this->request->param('partner_id', 0)
        ));
    }

    /** 生成/重算月度对账单 */
    public function billGenerate()
    {
        return app('json')->success($this->repository->generateBill(
            (int)$this->request->param('partner_id', 0),
            (string)$this->request->param('month', ''),
            $this->uid(),
            false
        ), '对账单已生成');
    }

    /** 合伙人确认对账单 */
    public function billConfirm()
    {
        return app('json')->success($this->repository->confirmBill(
            $this->uid(),
            (int)$this->request->param('bill_id', 0)
        ), '已确认');
    }

    /** 结算打款流水 */
    public function payouts()
    {
        return app('json')->success($this->repository->payoutsByUid(
            $this->uid(),
            (int)$this->request->param('partner_id', 0)
        ));
    }

    /** 合伙人：创建下级邀请码（分销员/推广员） */
    public function inviteCreate()
    {
        return app('json')->success($this->repository->createInvite(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            (string)$this->request->param('role', '')
        ));
    }

    /** 合伙人：重新获取已创建邀请码的二维码（停用/过期不可下载） */
    public function inviteQr()
    {
        return app('json')->success($this->repository->inviteQrByCode(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            (string)$this->request->param('code', '')
        ));
    }

    /** 合伙人：邀请码列表 */
    public function inviteList()
    {
        return app('json')->success($this->repository->invites(
            $this->uid(),
            (int)$this->request->param('partner_id', 0)
        ));
    }

    /** 合伙人：停用/启用邀请码 */
    public function inviteToggle()
    {
        return app('json')->success($this->repository->toggleInvite(
            $this->uid(),
            (int)$this->request->param('partner_id', 0),
            (string)$this->request->param('code', ''),
            (int)$this->request->param('status', 0)
        ), '已更新');
    }

    /** 扫码用户：接受区域合伙人邀请 */
    public function inviteBind()
    {
        return app('json')->success($this->repository->bindInvite(
            $this->uid(),
            (string)$this->request->param('code', '')
        ), '已加入');
    }

    /** 平台：合伙人列表 */
    public function lst()
    {
        $this->assertReviewer();
        return app('json')->success($this->repository->lst(
            $this->request->params(['page', 'limit', 'level', 'keyword'])
        ));
    }

    /** 平台：指定/更新合伙人 */
    public function assign()
    {
        $this->assertReviewer();
        return app('json')->success($this->repository->assign(
            $this->request->params(['uid', 'phone', 'level', 'region_name', 'city_names', 'rate']),
            $this->uid()
        ), '已保存');
    }

    /** 平台：停用合伙人 */
    public function remove()
    {
        $this->assertReviewer();
        return app('json')->success($this->repository->remove(
            (int)$this->request->param('partner_id', 0),
            $this->uid()
        ), '已停用');
    }
}
