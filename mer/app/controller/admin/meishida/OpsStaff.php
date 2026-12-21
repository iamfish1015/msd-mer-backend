<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 平台后台 配送员/仓管 控制器（薄壳）
// | 状态：**未部署**
// | 路由：route/admin/meishidaOpsStaff.php（前缀 /sys/meishida/ops-staff）
// | 职责：取平台身份 → 判权（courier.* / warehouse.*）→ 调 Service → 统一响应
// | 红线：本文件不写 SQL；mer_id 不接受前端传（平台侧豁免，但写入 owner_type=merchant_self 一律拒绝）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\ops\OpsStaffAuditService;
use app\common\services\meishida\ops\OpsStaffDispatchService;
use app\common\services\meishida\ops\OpsStaffPerm;
use app\common\services\meishida\ops\OpsStaffQueryService;
use app\common\services\meishida\ops\OpsStaffShiftService;
use app\common\services\meishida\ops\OpsStaffWriteService;
use crmeb\basic\BaseController;
use think\App;

class OpsStaff extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    // =================================================================
    // 查询
    // =================================================================

    /** 列表：staff_type=courier 走 courier.view；staff_type=warehouse 走 warehouse.view */
    public function lst()
    {
        try {
            $ctx = $this->adminCtx();
            $type = $this->staffType();
            $this->assertCan($ctx, $type === 'warehouse' ? 'warehouse.view' : 'courier.view');
            return LogisticsResponse::ok(
                app()->make(OpsStaffQueryService::class)->lst($ctx, $this->request->param(), $type)
            );
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/lst');
        }
    }

    /** 详情 */
    public function detail()
    {
        try {
            $ctx = $this->adminCtx();
            $id = (int)$this->request->param('staff_id', 0);
            $this->assertCan($ctx, 'courier.view');            // 先过最宽读码
            $row = app()->make(OpsStaffQueryService::class)->detail($ctx, $id);
            // 仓管记录再收一道：没有 warehouse.view 的人即使拿到 id 也看不到仓管
            if (($row['staff_type'] ?? '') === 'warehouse') {
                $this->assertCan($ctx, 'warehouse.view');
            }
            return LogisticsResponse::ok($row);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/detail');
        }
    }

    /** 下拉选项（仓 / 班次 / 合作方 / 可派单配送员） */
    public function options()
    {
        try {
            $ctx = $this->adminCtx();
            $this->assertCan($ctx, 'courier.view');
            return LogisticsResponse::ok(app()->make(OpsStaffQueryService::class)->options($ctx));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/options');
        }
    }

    /** 在岗视图：班次 + 在岗 + 在途 + 今日送达 */
    public function onDuty()
    {
        try {
            $ctx = $this->adminCtx();
            $type = $this->staffType();
            $this->assertCan($ctx, $type === 'warehouse' ? 'warehouse.view' : 'courier.view');
            return LogisticsResponse::ok(
                app()->make(OpsStaffQueryService::class)->onDuty($ctx, $this->request->param(), $type)
            );
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/on-duty');
        }
    }

    // =================================================================
    // 写
    // =================================================================

    /** 新增（平台建：own / partner；owner_type=merchant_self 一律拒绝） */
    public function create()
    {
        try {
            $ctx = $this->adminCtx();
            $data = $this->request->param();
            $type = isset($data['staff_type']) ? (string)$data['staff_type'] : 'courier';
            $this->assertCan($ctx, $type === 'warehouse' ? 'warehouse.manage' : 'courier.manage');
            return LogisticsResponse::ok(app()->make(OpsStaffWriteService::class)->create($ctx, $data));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/create');
        }
    }

    /** 编辑（不允许改 owner_type / mer_id / 审批字段） */
    public function update()
    {
        try {
            $ctx = $this->adminCtx();
            $data = $this->request->param();
            $data['staff_id'] = (int)($data['staff_id'] ?? 0);
            $row = app()->make(OpsStaffQueryService::class)->detail($ctx, $data['staff_id']);
            $this->assertCan($ctx, ($row['staff_type'] ?? '') === 'warehouse' ? 'warehouse.manage' : 'courier.manage');
            return LogisticsResponse::ok(app()->make(OpsStaffWriteService::class)->update($ctx, $data));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/update');
        }
    }

    /** 启用 / 停用 */
    public function status()
    {
        try {
            $ctx = $this->adminCtx();
            $id = (int)$this->request->param('staff_id', 0);
            $row = app()->make(OpsStaffQueryService::class)->detail($ctx, $id);
            $this->assertCan($ctx, ($row['staff_type'] ?? '') === 'warehouse' ? 'warehouse.manage' : 'courier.manage');
            return LogisticsResponse::ok(app()->make(OpsStaffWriteService::class)->setStatus(
                $ctx,
                $id,
                (int)$this->request->param('status', 0)
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/status');
        }
    }

    /** 绑定微信（uid 来自扫码/小程序授权结果，平台不用手输 openid） */
    public function bindWechat()
    {
        try {
            $ctx = $this->adminCtx();
            $id = (int)$this->request->param('staff_id', 0);
            $row = app()->make(OpsStaffQueryService::class)->detail($ctx, $id);
            $this->assertCan($ctx, ($row['staff_type'] ?? '') === 'warehouse' ? 'warehouse.manage' : 'courier.manage');
            return LogisticsResponse::ok(app()->make(OpsStaffWriteService::class)->bindWechat(
                $ctx,
                $id,
                (int)$this->request->param('uid', 0)
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/bind-wechat');
        }
    }

    // =================================================================
    // 审批 / 排班 / 派单
    // =================================================================

    /** 审批商户自建配送员：approve=1 通过；approve=0 驳回（remark 必填） */
    public function audit()
    {
        try {
            $ctx = $this->adminCtx();
            $this->assertCan($ctx, 'courier.approve');
            return LogisticsResponse::ok(app()->make(OpsStaffAuditService::class)->audit(
                $ctx,
                (int)$this->request->param('staff_id', 0),
                (int)$this->request->param('approve', 0),
                (string)$this->request->param('remark', '')
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/audit');
        }
    }

    /** 排班：shift=班次，on_duty=0/1 */
    public function shift()
    {
        try {
            $ctx = $this->adminCtx();
            $id = (int)$this->request->param('staff_id', 0);
            $row = app()->make(OpsStaffQueryService::class)->detail($ctx, $id);
            $this->assertCan($ctx, ($row['staff_type'] ?? '') === 'warehouse' ? 'warehouse.manage' : 'courier.manage');
            return LogisticsResponse::ok(app()->make(OpsStaffShiftService::class)->save($ctx, [
                'staff_id' => $id,
                'shift' => (string)$this->request->param('shift', ''),
                'on_duty' => $this->request->param('on_duty', null),
            ]));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/shift');
        }
    }

    /** 派单：batch_no + staff_id（可多个）+ 订单列表（可选，用于写节点留痕） */
    public function dispatch()
    {
        try {
            $ctx = $this->adminCtx();
            $this->assertCan($ctx, 'courier.manage');
            return LogisticsResponse::ok(app()->make(OpsStaffDispatchService::class)->dispatch(
                $ctx,
                (string)$this->request->param('batch_no', ''),
                (array)$this->request->param('staff_id', []),
                (array)$this->request->param('orders', [])
            ));
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/ops-staff/dispatch');
        }
    }

    // =================================================================
    // 内部
    // =================================================================

    /** 平台身份上下文（AdminAuthMiddleware 已保证登录；这里只取最小字段） */
    private function adminCtx(): array
    {
        $admin = $this->request->adminInfo();
        if (!$admin) {
            throw \app\common\services\meishida\logistics\LogisticsException::of(
                \app\common\services\meishida\logistics\LogisticsErrorCode::ROLE_DENIED,
                '未登录或登录已过期'
            );
        }
        // V5.11 部署修正：CRMEB 的 adminInfo()->roles 是数组（不是字符串），
        // 原写法 (string)($admin->roles ?? '') 会触发 "Array to string conversion"，
        // 被 fromException 兜成 503，导致 11 条平台接口全部不可用。这里按数组归一为逗号串。
        $roles = $admin->roles ?? '';
        if (is_array($roles)) {
            $roles = implode(',', array_map('strval', $roles));
        }
        return [
            'admin_id' => (int)$admin->admin_id,
            'account' => (string)($admin->account ?? ''),
            'level' => (int)($admin->level ?? 1),
            'roles' => (string)$roles,
            'scope' => 'platform',
        ];
    }

    /** staff_type 入参归一（缺省 courier） */
    private function staffType(): string
    {
        $t = (string)$this->request->param('staff_type', 'courier');
        return $t === 'warehouse' ? 'warehouse' : 'courier';
    }

    /** 代码层权限码判定（fail-closed：取不到码集即拒） */
    private function assertCan(array $ctx, string $code): void
    {
        /** @var OpsStaffPerm $perm */
        $perm = app()->make(OpsStaffPerm::class);
        if (!$perm->can($ctx, $code)) {
            throw \app\common\services\meishida\logistics\LogisticsException::of(
                \app\common\services\meishida\logistics\LogisticsErrorCode::ROLE_DENIED,
                '无此权限：「' . OpsStaffPerm::nameOf($code) . '」'
            );
        }
    }
}
