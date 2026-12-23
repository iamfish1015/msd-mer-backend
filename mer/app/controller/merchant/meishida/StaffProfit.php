<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户后台 业务员内部分润
// | 路由前缀：/merchant/meishida/staff-profit/*
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\MerchantStaffProfitRepository;
use app\common\services\meishida\ProfitSimService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class StaffProfit extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantStaffProfitRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 仅商户主账号可设置；子账号只读 */
    private function admin(): void
    {
        $admin = $this->request->adminInfo();
        if ((int)($admin['level'] ?? 0) !== 0) {
            throw new ValidateException('仅品牌管理员可设置业务员分润');
        }
    }

    public function lst()
    {
        return app('json')->success($this->repository->lst((int)$this->request->merId()));
    }

    public function save()
    {
        $this->admin();
        $staffUid = (int)$this->request->param('staff_uid', 0);
        $ratio = (float)$this->request->param('ratio', 0);
        $remark = (string)$this->request->param('remark', '');
        $payoutMode = (int)$this->request->param('payout_mode', 1);
        return app('json')->success(
            $this->repository->save((int)$this->request->merId(), $staffUid, $ratio, $remark, $payoutMode)
        );
    }

    public function remove()
    {
        $this->admin();
        $staffUid = (int)$this->request->param('staffUid', 0);
        if ($staffUid <= 0) throw new ValidateException('请选择业务员');
        $this->repository->remove((int)$this->request->merId(), $staffUid);
        return app('json')->success('已停用');
    }

    // ==================================================================
    // 1.0.269 · 分润测算（只读试算；不写库、不改配置、不落提成台账；AI 仅解释）
    // ==================================================================

    /** GET /mer/meishida/staff-profit/sim-config（开关/本店上限/默认值；不调模型、不占限流） */
    public function simConfig()
    {
        $admin = $this->request->adminInfo();
        $canSave = (int)($admin['level'] ?? 0) === 0;
        return app('json')->success(app()->make(ProfitSimService::class)->staffConfig(
            (int)$this->request->merId(),
            (int)$this->request->adminId(),
            $canSave
        ));
    }

    /** POST /mer/meishida/staff-profit/simulate（业务员提成试算；开关关→200 enabled=false；参数非法→envelope 400） */
    public function simulate()
    {
        $admin = $this->request->adminInfo();
        $canSave = (int)($admin['level'] ?? 0) === 0;
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        try {
            $res = app()->make(ProfitSimService::class)->staffSimulate(
                (int)$this->request->merId(),
                (int)$this->request->adminId(),
                $raw,
                $canSave
            );
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_profit_sim] staff simulate 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return app('json')->fail('测算服务暂不可用，请稍后重试');
        }
        return app('json')->success($res);
    }
}
