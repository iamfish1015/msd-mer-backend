<?php
// +----------------------------------------------------------------------
// | 每食达 V3 Phase1 · B1 工作台只读接口（Workbench BFF）
// | 路由：GET /sys/meishida/workbench/summary（节点 meishida/workbench/summary = 12391）
// |       GET /sys/meishida/workbench/lst    （节点 meishida/workbench/lst    = 12392）
// | 权限：AdminTokenMiddleware + AdminAuthMiddleware（_form 与菜单节点 route 一一对应；节点见 01-menu-ia.sql）
// | 边界：仅只读 GET；不写库、不新增表、不缓存敏感数据；旧 /sys/meishida/todo/* 保留不动。
// | 权限降级：summary/lst 本身由中间件鉴权（无权限按现有语义 400/403）；
// |           有工作台权限但缺目标处理页权限时，接口仍 200，对应 group can_access=false + access_note；
// |           单组 SQL 失败由仓储降级为 count=null/error=true，不整体 500。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\WorkbenchRepository;
use crmeb\basic\BaseController;
use think\App;

class Workbench extends BaseController
{
    /** @var WorkbenchRepository */
    protected $repository;

    public function __construct(App $app, WorkbenchRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 工作台汇总：12 组待办/风险 + 存量体检 + KPI + caps（只读，单组失败降级） */
    public function summary()
    {
        return app('json')->success($this->repository->summary($this->accessMap(), $this->caps()));
    }

    /** 工作台任务列表：type=all|各 group key；等待最久优先；分页（只读） */
    public function lst()
    {
        $type = (string)$this->request->param('type', 'all');
        if ($this->repository->normalizeType($type) === null) {
            return app('json')->fail('工作台任务类型不合法（可选 all / product_pending / negative_profit / no_cost / compliance / join / after_sale / logistics_exception / zero_pay / withdraw / rfq / pay_alert / profit_v2）');
        }
        [$page, $limit] = $this->getPage();
        return app('json')->success(
            $this->repository->lst($type, (int)$page, (int)$limit, $this->accessMap(), $this->caps())
        );
    }

    /**
     * 目标处理页可达性（按当前管理员对目标页列表/处置节点的实时判权；超管 level=0 天然放行）。
     * 仅用于前端把「去处理」降级为无权限提示；接口本身鉴权由中间件 + 工作台节点完成。
     */
    private function accessMap(): array
    {
        $note = '当前账号无该处理页权限，需在「设置 → 权限管理 → 角色权限」勾选对应菜单后重试';
        $mk = function (string $node) use ($note): array {
            $ok = $this->allowed($node);
            return ['can_access' => $ok, 'access_note' => $ok ? '' : $note];
        };
        return [
            WorkbenchRepository::TYPE_PRODUCT_PENDING => $mk('meishida/product/audit/lst'),
            WorkbenchRepository::TYPE_NEGATIVE_PROFIT => $mk('meishida/product/audit/lst'),
            WorkbenchRepository::TYPE_NO_COST => $mk('meishida/product/manage/lst'),
            WorkbenchRepository::TYPE_COMPLIANCE => $mk('meishida/product/manage/lst'),
            WorkbenchRepository::TYPE_JOIN => $mk('meishida/beta-apply/lst'),
            WorkbenchRepository::TYPE_AFTER_SALE => $mk('meishidaAfterSaleLst'),
            WorkbenchRepository::TYPE_LOGISTICS_EXCEPTION => $mk('meishidaLogisticsExceptionResolve'),
            WorkbenchRepository::TYPE_ZERO_PAY => $mk('meishidaZeroPayLst'),
            WorkbenchRepository::TYPE_WITHDRAW => $mk('meishida/settlement/withdraw/lst'),
            WorkbenchRepository::TYPE_RFQ => $mk('meishida/market-manage/rfq/lst'),
            WorkbenchRepository::TYPE_PAY_ALERT => $mk('meishida/pay-monitor/lst'),
            WorkbenchRepository::TYPE_PROFIT_V2 => [
                'can_access' => false,
                'access_note' => '分润 V2 未启用（开关=0），仅展示 open 告警，不提供操作入口',
            ],
        ];
    }

    /** 当前账号动作/入口能力（供前端展示降级；不替代后端鉴权） */
    private function caps(): array
    {
        $caps = [
            'workbench_summary' => $this->allowed('meishida/workbench/summary'),
            'workbench_lst' => $this->allowed('meishida/workbench/lst'),
        ];
        foreach ($this->accessMap() as $key => $a) {
            $caps[$key] = !empty($a['can_access']);
        }
        // 分润 V2 入口能力单独按 V2 节点判权（当前 role22 无；仅作为展示提示）
        $caps[WorkbenchRepository::TYPE_PROFIT_V2] = $this->allowed('msdProfitV2Boot');
        return $caps;
    }

    /** 当前管理员对指定权限节点的实时判权（超管恒 true） */
    private function allowed(string $node): bool
    {
        $admin = $this->request->adminInfo();
        if ((int)($admin['level'] ?? 1) === 0) return true;
        try {
            return (bool)$this->request->checkAuth($node, []);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
