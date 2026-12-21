<?php
// +----------------------------------------------------------------------
// | 每食达 阶段2：平台后台分润（全局规则/汇总）
// | 路由前缀：/sys/meishida/profit/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\ProfitBatchRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use app\common\repositories\meishida\ProfitReportRepository;
use app\common\repositories\meishida\ProfitRoleOverrideRepository;
use app\common\repositories\meishida\ProfitRuleRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\repositories\meishida\RoleApplyRepository;
use app\common\repositories\meishida\RoleBindingRepository;
use app\common\repositories\meishida\RoleIncomeRepository;
use app\common\services\meishida\IdentityConflictGuard;
use app\common\services\meishida\OwnershipAdminService;
use crmeb\basic\BaseController;
use think\App;

class Profit extends BaseController
{
    protected $ruleRepo;
    protected $calcRepo;
    protected $batchRepo;

    public function __construct(App $app, ProfitRuleRepository $ruleRepo, ProfitCalcRepository $calcRepo, ProfitBatchRepository $batchRepo)
    {
        parent::__construct($app);
        $this->ruleRepo = $ruleRepo;
        $this->calcRepo = $calcRepo;
        $this->batchRepo = $batchRepo;
    }

    public function rules()
    {
        $where = [];
        if ($this->request->param('mer_id', null) !== null) $where['mer_id'] = (int)$this->request->param('mer_id', 0);
        if ($this->request->param('product_id', null) !== null) $where['product_id'] = (int)$this->request->param('product_id', 0);
        return app('json')->success($this->ruleRepo->lst(
            $where,
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20)
        ));
    }

    /** 保存全局规则（mer_id=0）或指定商户规则 */
    public function saveRule()
    {
        $data = $this->request->params(['rule_name', 'items', 'effective_from', 'effective_to', 'remark', 'mer_id', 'product_id']);
        if (is_string($data['items'] ?? null)) $data['items'] = json_decode($data['items'], true) ?: [];
        // 动态区间引擎：客户端回写比例 + 服务端可选归一（normalize=1 时以服务端结果为准）
        $data['normalize'] = (int)$this->request->param('normalize', 0) === 1;
        $data['target_total'] = (int)$this->request->param('target_total', 0);
        $data['edited_role'] = (string)$this->request->param('edited_role', '');
        $data['range_mode'] = (string)$this->request->param('range_mode', 'platform');
        // 权限层级：按调用者身份（超管/运营/区域）校验可编辑角色、区间、作用范围与审核
        $identity = $this->ruleRepo->callerIdentity('admin');
        return app('json')->success($this->ruleRepo->save($data, (int)$this->request->adminId(), $identity));
    }

    /**
     * 分润比例区间/上限配置（后台设置页读取）
     * 口径：角色合计 + 商户留存 ≡ 100%；硬上限 100%；>90% 转审核；
     *      分销员平台区间 30%–60%、默认 30%；上级自定义区间 10%–60%。
     * 权限层级：按调用者身份返回 role/editableRoles/ranges/needAudit/scope（超管 0–100%）。
     */
    public function ruleLimits()
    {
        return app('json')->success($this->ruleRepo->limitConfig($this->ruleRepo->callerIdentity('admin')));
    }

    public function disableRule($ruleId)
    {
        return app('json')->success($this->ruleRepo->disable((int)$ruleId));
    }

    /** 审核 >90% 的待审规则 */
    public function auditRule()
    {
        $identity = $this->ruleRepo->callerIdentity('admin');
        if ((string)$identity['level'] !== 'L0') {
            return app('json')->fail('仅平台超管可审核分润规则');
        }
        $ruleId = (int)$this->request->param('rule_id', 0);
        $approve = (int)$this->request->param('approve', 0);
        $remark = (string)$this->request->param('remark', '');
        if ($ruleId <= 0) return app('json')->fail('缺少规则ID');
        return app('json')->success($this->ruleRepo->audit($ruleId, $approve, (int)$this->request->adminId(), $remark));
    }

    // ==================================================================
    // 上级 → 下属分销员 自定义比例（覆盖表；10%–60% 且不得超商户/平台已设上限）
    // 生效优先级：商户级覆盖 > 全商户覆盖 > 平台/商户规则 > 角色默认值
    // ==================================================================

    /** 覆盖比例列表（支持上级/下属/商户筛选） */
    public function overrides()
    {
        /** @var ProfitRoleOverrideRepository $repo */
        $repo = app()->make(ProfitRoleOverrideRepository::class);
        $where = [];
        if ($this->request->param('parent_uid', '') !== '') $where['parent_uid'] = (int)$this->request->param('parent_uid');
        if ($this->request->param('parent_role', '') !== '') $where['parent_role'] = (string)$this->request->param('parent_role');
        if ($this->request->param('child_uid', '') !== '') $where['child_uid'] = (int)$this->request->param('child_uid');
        if ($this->request->param('mer_id', '') !== '') $where['mer_id'] = (int)$this->request->param('mer_id');
        if ($this->request->param('status', '') !== '') $where['status'] = (int)$this->request->param('status');
        $result = $repo->lst(
            $where,
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20)
        );
        $result['override_min'] = (int)$this->ruleRepo->limitConfig(['level' => 'L4'])['override']['min'];
        $result['override_max'] = (int)$this->ruleRepo->limitConfig(['level' => 'L4'])['override']['max'];
        return app('json')->success($result);
    }

    /** 保存覆盖比例（平台/运营代上级录入，按 L4 上级身份校验 10%–60% + 上限） */
    public function saveOverride()
    {
        $data = $this->request->params([
            'parent_uid', 'parent_role', 'child_uid', 'mer_id', 'rate',
            'effective_from', 'effective_to', 'remark', 'status',
        ]);
        /** @var ProfitRoleOverrideRepository $repo */
        $repo = app()->make(ProfitRoleOverrideRepository::class);
        $result = $repo->save($data, $this->ruleRepo->callerIdentity('admin'), (int)$this->request->adminId());
        $this->oplog('save', (int)$result['override_id'], '上级自定义分销员比例', array_merge($data, ['result' => $result]));
        return app('json')->success($result);
    }

    /** 停用覆盖比例 */
    public function deleteOverride($overrideId)
    {
        /** @var ProfitRoleOverrideRepository $repo */
        $repo = app()->make(ProfitRoleOverrideRepository::class);
        $result = $repo->remove((int)$overrideId, $this->ruleRepo->callerIdentity('admin'));
        $this->oplog('delete', (int)$overrideId, '停用上级自定义分销员比例', $result);
        return app('json')->success($result);
    }

    /** 指定商户利润汇总 */
    public function summary()
    {
        $merId = (int)$this->request->param('mer_id', 0);
        return app('json')->success($this->calcRepo->summary($merId, (string)$this->request->param('month', '')));
    }

    /** 分润周结批次列表 */
    public function batches()
    {
        return app('json')->success($this->batchRepo->batches(
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->param('page', 1),
            (int)$this->request->param('limit', 20),
            (string)$this->request->param('week_no', '')
        ));
    }

    /** 分润批次详情 */
    public function batchDetail($batchId)
    {
        $detail = $this->batchRepo->detail((int)$batchId);
        if (!$detail) return app('json')->fail('批次不存在');
        return app('json')->success($detail);
    }

    /** 执行分润周结 */
    public function runBatch()
    {
        $result = $this->batchRepo->runWeekly(
            (string)$this->request->param('week_no', ''),
            (int)$this->request->param('mer_id', 0),
            (int)$this->request->adminId(),
            (bool)$this->request->param('dry_run', false)
        );
        return app('json')->success($result);
    }

    /** 确认分润批次（确认后角色分润自动入账） */
    public function confirmBatch($batchId)
    {
        $ok = $this->batchRepo->confirm((int)$batchId, (int)$this->request->adminId());
        return $ok ? app('json')->success([]) : app('json')->fail('批次不存在');
    }

    /** 角色收益流水 */
    public function incomes()
    {
        return app('json')->success(app()->make(RoleIncomeRepository::class)->adminList([
            'uid' => (int)$this->request->param('uid', 0),
            'role_key' => (string)$this->request->param('role_key', ''),
            'batch_no' => (string)$this->request->param('batch_no', ''),
            'status' => $this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ], (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)));
    }

    /** 补入账（幂等）：指定批次或全部已出批次 */
    public function creditBatch($batchId = 0)
    {
        $repo = app()->make(RoleIncomeRepository::class);
        $result = (int)$batchId > 0 ? $repo->creditBatch((int)$batchId) : $repo->creditAll();
        return app('json')->success($result);
    }

    // ==================================================================
    // 兼身份「单笔订单禁双拿」冲突日志（2026-12-12 B 方案）
    // 口径：允许兼身份，但同一笔订单同一 uid 只发一条收益；
    //      本接口回答「为什么这单没发」——按 uid / 订单 / 原因筛选。
    // ==================================================================

    public function conflictLogs()
    {
        return app('json')->success(app()->make(IdentityConflictGuard::class)->conflictLogs([
            'uid' => (int)$this->request->param('uid', 0),
            'order_id' => (int)$this->request->param('order_id', 0),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'reason_code' => (string)$this->request->param('reason_code', ''),
            'candidate_type' => (string)$this->request->param('candidate_type', ''),
            'source' => (string)$this->request->param('source', ''),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
        ], (int)$this->request->param('page', 1), (int)$this->request->param('limit', 20)));
    }

    public function conflictSummary()
    {
        return app('json')->success(app()->make(IdentityConflictGuard::class)->conflictSummary());
    }

    /** 现行分润报表汇总（与旧佣金分栏，不合计） */
    public function reportSummary()
    {
        return app('json')->success(app()->make(ProfitReportRepository::class)->summary($this->reportWhere()));
    }

    /** 现行分润报表明细：merchant / role */
    public function reportBreakdown()
    {
        $type = (string)$this->request->param('type', 'merchant');
        $map = ['merchant' => 'byMerchant', 'role' => 'byRole'];
        if (!isset($map[$type])) return app('json')->fail('报表类型无效');
        $repo = app()->make(ProfitReportRepository::class);
        return app('json')->success($repo->{$map[$type]}($this->reportWhere()));
    }

    /** 服务商/团长收益绑定列表 */
    public function bindings()
    {
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(100, max(1, (int)$this->request->param('limit', 20)));
        return app('json')->success(app()->make(RoleBindingRepository::class)->lst([
            'role_key' => (string)$this->request->param('role_key', ''),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'status' => $this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
            'page' => $page,
            'limit' => $limit,
        ]));
    }

    /** 保存服务商/团长绑定 */
    public function saveBinding()
    {
        $data = $this->request->params(['role_key', 'uid', 'phone', 'mer_id', 'name']);
        // P0：白名单（补分销员）/用户启用/商户/冲突/资格校验 + 审计统一走 OwnershipAdminService
        $res = app()->make(OwnershipAdminService::class)->saveRoleBinding($data, $this->adminContext());
        $msg = !empty($res['updated']) ? '绑定已更新' : '绑定已保存';
        return app('json')->success($msg, $res);
    }

    /** 删除（软删）绑定 */
    public function deleteBinding($id)
    {
        $res = app()->make(OwnershipAdminService::class)->deleteRoleBinding((int)$id, $this->adminContext());
        return app('json')->success(!empty($res['already_deleted']) ? '该绑定已删除' : '已删除绑定', $res);
    }

    /** 服务商/团长入驻申请列表 */
    public function roleApplies()
    {
        return app('json')->success(app()->make(RoleApplyRepository::class)->lst([
            'role_key' => (string)$this->request->param('role_key', ''),
            'status' => $this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
            'page' => (int)$this->request->param('page', 1),
            'limit' => (int)$this->request->param('limit', 20),
        ]));
    }

    /** 审核入驻申请：status=1 通过（自动写绑定）/ 2 驳回 */
    public function auditRoleApply()
    {
        return app('json')->success(app()->make(RoleApplyRepository::class)->audit(
            (int)$this->request->param('id', 0),
            (int)$this->request->param('status', 0),
            (int)$this->request->adminId(),
            (string)$this->request->param('fail_msg', '')
        ));
    }

    private function reportWhere(): array
    {
        $where = [];
        if ($this->request->param('mer_id', '') !== '') $where['mer_id'] = (int)$this->request->param('mer_id');
        if ($this->request->param('start_time', '')) $where['start_time'] = (string)$this->request->param('start_time');
        if ($this->request->param('end_time', '')) $where['end_time'] = (string)$this->request->param('end_time');
        return $where;
    }

    /** 当前管理员最小上下文（仅 admin_id/account；不取手机号等 PII） */
    private function adminContext(): array
    {
        $adminId = (int)$this->request->adminId();
        $account = '';
        try {
            $info = $this->request->adminInfo();
            if (is_object($info)) {
                $account = (string)($info->account ?? '');
            } elseif (is_array($info)) {
                $account = (string)($info['account'] ?? '');
            }
        } catch (\Throwable $e) {
        }
        return ['admin_id' => $adminId, 'account' => $account];
    }

    /** 操作留痕（覆盖比例调整审计；日志表异常不影响主流程） */
    private function oplog(string $action, int $targetId, string $remark, array $after = []): void
    {
        try {
            $admin = $this->request->adminInfo();
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(),
                (string)($admin['account'] ?? ''),
                'meishida_profit_override',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
        }
    }
}
