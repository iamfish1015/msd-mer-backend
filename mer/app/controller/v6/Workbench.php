<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台工作台（只读）
// |   GET /v6/api/workbench          旧：4 KPI + 4 条待办 + 7 日趋势（保留不动，兼容旧前端）
// |   GET /v6/api/workbench/summary  新：今日待办卡体系聚合（2026-12-21 工作台改造）
// +----------------------------------------------------------------------
// | 权限码：workbench.view（路由声明）；超管直通
// | summary 内部再按「各类别自己的权限码」逐类裁剪（product.audit.view / merchant.apply.view /
// |   order.refund.audit / fulfill.exception.handle / profit.settle.view / product.manage.view）；
// |   没权限的类别不下发数字（count=null）+ access_note，前端据此不渲染卡片并说明原因。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6Support;
use app\common\services\v6\V6WorkbenchService;
use app\common\services\v6\V6WorkbenchSummaryService;
use crmeb\basic\BaseController;
use think\App;

class Workbench extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function index()
    {
        /** @var V6WorkbenchService $svc */
        $svc = app()->make(V6WorkbenchService::class);
        $data = $svc->platform();
        return V6Support::ok($data, (array)($data['degraded'] ?? []));
    }

    /**
     * GET /v6/api/workbench/summary
     * 平台工作台「今日待办」聚合：8 类待办卡（含三态细分/前 3 条明细/深链）+ 经营/健康 KPI + 存量体检。
     * 只读；不回写任何数据；不改任何既有接口行为。
     */
    public function summary()
    {
        /** @var V6WorkbenchSummaryService $svc */
        $svc = app()->make(V6WorkbenchSummaryService::class);
        $data = $svc->platform($this->admin());
        return V6Support::ok($data, (array)($data['degraded'] ?? []));
    }

    /** 当前平台管理员（V6PlatformAuthMiddleware 注入；取不到按空数组 → 权限 fail-closed） */
    private function admin(): array
    {
        try {
            $admin = $this->request->adminInfo();
            return is_array($admin) ? $admin : (array)$admin;
        } catch (\Throwable $e) {
            return ['admin_id' => 0, 'account' => '', 'level' => 1];
        }
    }
}
