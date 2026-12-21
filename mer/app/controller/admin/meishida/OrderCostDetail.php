<?php
// +----------------------------------------------------------------------
// | 每食达 P0-6：订单成本/费用明细（平台后台）
// | P1 T6（2026-12-14）新增：
// |   - state：锁定状态（订单状态/明细锁定/毛利锁定/可编辑性）
// |   - caliber：成本口径（供货价/成本模块/订单级成本汇总，用于毛利池核对）
// |   - proxy：平台代录（商户未录成本的订单；记录操作人/时间/来源，锁定）
// |   - adjust：平台调账（只追加行 + operation_log 审计；毛利锁定后拒绝）
// |   - lock：锁毛利（成本口径定稿；成本缺失拒绝并写 cost_missing 告警）
// | 注意：旧 save/lst/summary 行为在开关关闭时与改造前完全一致（生产兼容）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaProfitV2CalcRepository;
use app\common\repositories\meishida\OrderCostDetailRepository;
use crmeb\basic\BaseController;
use think\App;

class OrderCostDetail extends BaseController
{
    protected $repository;

    public function __construct(App $app, OrderCostDetailRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        return app('json')->success(['list' => $this->repository->lst($orderId)]);
    }

    public function summary()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        return app('json')->success($this->repository->summary($orderId));
    }

    public function save()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $merId = (int)$this->request->param('mer_id', 0);
        $items = $this->paramItems();
        return app('json')->success($this->repository->replaceOrder($orderId, $merId, $items));
    }

    /** 锁定状态（T6） */
    public function state()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        return app('json')->success($this->repository->lockState($orderId));
    }

    /** 成本口径（T6）：订单级成本按类型汇总 + 毛利池公式说明 */
    public function caliber()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        return app('json')->success($this->repository->costCaliber($orderId));
    }

    /** 平台代录（商户未录成本时；记录操作人/时间/来源） */
    public function proxy()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $merId = (int)$this->request->param('mer_id', 0);
        $items = $this->paramItems();
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        try {
            $one = $this->repository->proxyRecord($orderId, $items, $this->operator(), $merId);
            return app('json')->success($one);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 平台调账（只追加行 + 审计） */
    public function adjust()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        $merId = (int)$this->request->param('mer_id', 0);
        $reason = (string)$this->request->param('reason', '');
        $items = $this->paramItems();
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        try {
            $one = $this->repository->adjustByPlatform($orderId, $items, $this->operator(), $reason, $merId);
            return app('json')->success($one);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 锁毛利（成本口径定稿；成本缺失拒绝 + cost_missing 告警） */
    public function lock()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) return app('json')->fail('缺少 order_id');
        try {
            /** @var MeishidaProfitV2CalcRepository $engine */
            $engine = app()->make(MeishidaProfitV2CalcRepository::class);
            if (!$engine->enabled()) return app('json')->fail('分润 v2 未启用，禁止锁毛利');
            $one = $engine->settleOrder($orderId, 'lock');
            return app('json')->success($one);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    private function paramItems(): array
    {
        $items = $this->request->param('items', []);
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        return is_array($items) ? $items : [];
    }

    /** @return array{operator_id:int,operator_account:string} */
    private function operator(): array
    {
        $admin = $this->request->adminInfo();
        return [
            'operator_id' => (int)$this->request->adminId(),
            'operator_account' => (string)($admin->account ?? ''),
        ];
    }
}
