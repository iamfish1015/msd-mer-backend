<?php
// +----------------------------------------------------------------------
// | 每食达 P1-1：商户业务员内部分润（小程序商户端）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MerchantProductRepository;
use app\common\repositories\meishida\MerchantStaffProfitRepository;
use app\common\services\meishida\ProfitSimService;
use think\exception\ValidateException;
use think\facade\Log;

class MerchantStaffProfitController extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantStaffProfitRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function staff(): array
    {
        // scope-batch（2026-12-20）：scoped 解析，多店账号不再串店
        return app()->make(MerchantProductRepository::class)
            ->scopedStaffRow((int)$this->request->uid(), (int)$this->request->param('mer_id', 0), false);
    }

    private function admin(): array
    {
        $staff = $this->staff();
        if ((int)$staff['role'] !== 1) throw new ValidateException('仅商户管理员可设置业务员分润');
        return $staff;
    }

    public function lst()
    {
        $staff = $this->admin();
        return app('json')->success($this->repository->lst((int)$staff['mer_id']));
    }

    public function save()
    {
        $staff = $this->admin();
        $staffUid = (int)$this->request->param('staff_uid', 0);
        $ratio = (float)$this->request->param('ratio', 0);
        $remark = (string)$this->request->param('remark', '');
        return app('json')->success(
            $this->repository->save((int)$staff['mer_id'], $staffUid, $ratio, $remark)
        );
    }

    public function remove()
    {
        $staff = $this->admin();
        $staffUid = (int)$this->request->param('staff_uid', 0);
        if ($staffUid <= 0) throw new ValidateException('请选择业务员');
        $this->repository->remove((int)$staff['mer_id'], $staffUid);
        return app('json')->success('已停用');
    }

    public function my()
    {
        $staff = $this->staff();
        return app('json')->success($this->repository->my((int)$staff['mer_id'], (int)$this->request->uid()));
    }

    // ==================================================================
    // 1.0.269 · 分润测算（小程序商户端，同口径；只读试算；AI 仅解释）
    // ==================================================================

    /** GET /api/meishida/merchant/staff-profit/sim-config */
    public function simConfig()
    {
        $staff = $this->admin();
        return app('json')->success(app()->make(ProfitSimService::class)->staffConfig(
            (int)$staff['mer_id'],
            (int)$this->request->uid(),
            true
        ));
    }

    /** POST /api/meishida/merchant/staff-profit/simulate */
    public function simulate()
    {
        $staff = $this->admin();
        $raw = $this->request->param();
        if (!is_array($raw)) $raw = [];
        try {
            $res = app()->make(ProfitSimService::class)->staffSimulate(
                (int)$staff['mer_id'],
                (int)$this->request->uid(),
                $raw,
                true
            );
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::warning('[msd_profit_sim] mini staff simulate 异常：' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            return app('json')->fail('测算服务暂不可用，请稍后重试');
        }
        return app('json')->success($res);
    }
}
