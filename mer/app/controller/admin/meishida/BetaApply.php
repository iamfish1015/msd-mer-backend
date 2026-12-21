<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台「商户入驻受理台」（B1）
// | 前缀：/sys/meishida/beta-apply
// | 能力：列表 / 详情 / 通过并开通商户 / 驳回 / 退回补件 / 统计 / 批量通过 / 导出
// | 数据源：eb_meishida_beta_apply（与 join 侧同表）；审核日志：eb_meishida_beta_apply_audit
// | V5 delta（2026-12-17，v5-be）：lst 每行补 can_edit/can_delete（按节点 12300/12306 或超管；
// |   删除另受「已开通商户且为该商户唯一有效申请」限制，与 delete 接口业务规则一致）。
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\BetaApplyAdminRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\services\meishida\AiAssistService;
use app\common\services\meishida\BetaApplyEditService;
use app\common\services\meishida\LicenseConsistencyService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Db;

class BetaApply extends BaseController
{
    protected $repository;

    public function __construct(App $app, BetaApplyAdminRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 列表：分页 + 状态/关键词/时间/资质等级/区域/阶段/超时筛选 */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = [
            'status' => (string)$this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
            'grade' => (string)$this->request->param('grade', ''),
            'region' => (string)$this->request->param('region', ''),
            'stage' => (string)$this->request->param('stage', ''),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
            'overdue' => (int)$this->request->param('overdue', 0),
        ];
        $slaHours = (int)$this->request->param('sla_hours', 0);
        $data = $this->repository->lst($where, (int)$page, (int)$limit, $slaHours);
        // V5 delta：权限（超管/节点 12300、12306）→ 行级 can_edit/can_delete；
        // can_delete 叠加 delete 接口同口径限制：已通过且已开通商户、且是该商户唯一有效申请 → 不可删。
        $permEdit = (bool)$this->request->checkAuth('meishida/beta-apply/update', []);
        $permDelete = (bool)$this->request->checkAuth('meishida/beta-apply/delete', []);
        $approvedCount = [];
        $approvedMerIds = [];
        foreach (($data['list'] ?? []) as $row) {
            if ((int)($row['status'] ?? 0) === 2 && (int)($row['mer_id'] ?? 0) > 0) {
                $approvedMerIds[(int)$row['mer_id']] = true;
            }
        }
        if ($approvedMerIds) {
            try {
                $rows = Db::name('meishida_beta_apply')->where('is_del', 0)->where('status', 2)
                    ->whereIn('mer_id', array_keys($approvedMerIds))
                    ->group('mer_id')->field('mer_id,COUNT(*) AS c')->select()->toArray();
                foreach ($rows as $r) $approvedCount[(int)$r['mer_id']] = (int)$r['c'];
            } catch (\Throwable $e) {
                $approvedCount = [];
            }
        }
        $editableStatus = BetaApplyEditService::EDITABLE_STATUS;
        $list = $data['list'] ?? [];
        foreach ($list as &$row) {
            $status = (int)($row['status'] ?? 0);
            $mid = (int)($row['mer_id'] ?? 0);
            $canEdit = $permEdit && in_array($status, $editableStatus, true);
            $soleApproved = ($status === 2 && $mid > 0 && (int)($approvedCount[$mid] ?? 0) <= 1);
            $row['can_edit'] = $canEdit;
            $row['can_delete'] = $permDelete && !$soleApproved;
        }
        unset($row);
        $data['list'] = $list;
        return app('json')->success($data);
    }

    /** 统计：待审/跟进/需补件/已通过/已驳回/超时（SLA） */
    public function stat()
    {
        $slaHours = (int)$this->request->param('sla_hours', 0);
        return app('json')->success($this->repository->stat($slaHours));
    }

    /** 详情：全字段 + 资质材料 + 场地 + 商品 + 审核历史 + 商户绑定 */
    public function detail($id)
    {
        $slaHours = (int)$this->request->param('sla_hours', 0);
        $data = $this->repository->detail((int)$id, $slaHours);
        // 执照 OCR 一致性（detail 即触发；24h 缓存；历史/缺 OCR 自动补 OCR；不写业务表）
        $licenseCheck = $this->licenseCheck($data);
        $data['license_check'] = $licenseCheck;
        // AI 审核助手元信息：只读、不触发模型、不写日志；前端仅在 enabled && can_use 时显示面板
        $aiMeta = $this->aiMeta();
        $aiMeta['hard_fail'] = $licenseCheck['hard_fail'];
        $aiMeta['consistency'] = $licenseCheck['consistency'];
        $aiMeta['hard_fail_count'] = $licenseCheck['hard_fail_count'];
        $aiMeta['ocr_ok'] = $licenseCheck['ocr_ok'];
        $aiMeta['license_checked'] = $licenseCheck['license_checked'];
        $data['ai_assist'] = $aiMeta;
        return app('json')->success($data);
    }

    /**
     * AI 审核助手（只建议、只草拟；不自动提交/不自动发送；只读业务表，只写 ai_assist_log）。
     * 入参：apply_id（必填）、force_refresh（可选 0/1）。
     * 开关关闭：HTTP 403（不调模型、不写 AI 日志）；无权限：既有 _form 节点鉴权拒绝；不存在：404；
     * 开启但无 key/超时/坏 JSON/限流：HTTP 200 + degraded=true + 规则清单 + 模板话术。
     */
    public function aiAssist()
    {
        $applyId = (int)$this->request->param('apply_id', 0);
        if ($applyId <= 0) return app('json')->code(400)->fail('缺少申请ID');
        if (!$this->request->checkAuth('meishida/beta-apply/ai-assist', [])) {
            return app('json')->code(403)->fail('没有权限访问');
        }
        $svc = app()->make(AiAssistService::class);
        if (!$svc->enabled()) {
            return app('json')->code(403)->fail('AI 审核助手未启用（msd_ai_review_assist_enabled=0）', [
                'enabled' => false, 'degraded' => true, 'fallback_reason' => 'switch_off',
            ]);
        }
        $forceRefresh = (int)$this->request->param('force_refresh', 0) === 1;
        try {
            $data = $svc->assistJoin($applyId, (int)$this->request->adminId(), $this->adminAccount(), $forceRefresh);
        } catch (ValidateException $e) {
            return app('json')->code(404)->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->code(500)->fail('AI 审核助手处理异常，请照常人工审核');
        }
        return app('json')->success('ok', $data);
    }

    /**
     * AI 助手轻量反馈（仅回填 ai_assist_log）：event=copy|adopt。
     * 不写业务表、不提交审核、不发送通知。
     */
    public function aiAssistFeedback()
    {
        $applyId = (int)$this->request->param('apply_id', 0);
        $assistId = trim((string)$this->request->param('ai_assist_id', ''));
        $event = trim((string)$this->request->param('event', ''));
        if ($applyId <= 0 || $assistId === '' || !in_array($event, ['copy', 'adopt'], true)) {
            return app('json')->code(400)->fail('参数错误');
        }
        if (!$this->request->checkAuth('meishida/beta-apply/ai-assist', [])) {
            return app('json')->code(403)->fail('没有权限访问');
        }
        $svc = app()->make(AiAssistService::class);
        if (!$svc->enabled()) {
            return app('json')->code(403)->fail('AI 审核助手未启用');
        }
        $script = (string)$this->request->param('script_used', '');
        if (!in_array($script, ['pass', 'return', 'reject'], true)) $script = '';
        $edited = (int)$this->request->param('script_edited', 0) ? 1 : 0;
        $res = $svc->feedback($applyId, $assistId, $event, (int)$this->request->adminId(), $this->adminAccount(), $script, $edited);
        return app('json')->success($res);
    }

    /** 通过并开通商户（幂等：已开通不重复建商户） */
    public function approve()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        // 通过硬闸门：hard_fail 非空 → 拒绝；OCR 未核对 → 需 license_checked=1；超管 override 默认关闭
        $gate = $this->licenseGate($id, (int)$this->request->param('license_checked', 0) === 1);
        if (empty($gate['allowed'])) {
            $this->oplog('approve_blocked', $id, (string)($gate['message'] ?? '通过闸门拒绝'), ['license_gate' => LicenseConsistencyService::gateSummary($gate)]);
            return app('json')->fail($gate['message'] ?: '无法通过：执照/信息一致性未通过', [
                'code' => $gate['code'] ?? 'license_gate_blocked',
                'license_gate' => LicenseConsistencyService::gateSummary($gate),
                'hard_fail' => $gate['hard_fail'] ?? [],
                'consistency' => $gate['consistency'] ?? [],
                'ocr_ok' => (bool)($gate['ocr_ok'] ?? false),
            ]);
        }
        $input = [
            'fast' => (int)$this->request->param('fast', 0),
            'mer_name' => (string)$this->request->param('mer_name', ''),
            'merchant_category_id' => (int)$this->request->param('merchant_category_id', 1),
            'mer_type_id' => (int)$this->request->param('mer_type_id', 1),
            'region_id' => (int)$this->request->param('region_id', 0),
            'license_checked' => (int)$this->request->param('license_checked', 0) === 1 ? 1 : 0,
        ];
        $data = $this->repository->approve((int)$this->request->adminId(), $this->adminAccount(), $id, $input);
        $ai = $this->recordAiDecision($id, 'approve');
        $after = $this->withAi($data, $ai);
        $after['license_gate'] = LicenseConsistencyService::gateSummary($gate);
        $this->oplog('approve', $id, '入驻审核通过', $after);
        return app('json')->success($data['message'] ?? '审核通过', $data);
    }

    /** 批量通过：逐条开通，单条失败不阻断其余 */
    public function batchApprove()
    {
        $ids = $this->request->param('ids', []);
        if (is_string($ids)) $ids = explode(',', $ids);
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
        if (!$ids) return app('json')->fail('请选择申请');
        $adminId = (int)$this->request->adminId();
        $account = $this->adminAccount();
        $success = [];
        $failed = [];
        $skipped = [];
        foreach ($ids as $id) {
            // 批量通过：不提供 license_checked 绕过；硬失败/OCR 未核对/评估异常一律跳过并返回 skipped
            $gate = $this->licenseGate($id, false);
            if (empty($gate['allowed'])) {
                $hf = [];
                foreach ((array)($gate['hard_fail'] ?? []) as $h) {
                    $hf[] = ['code' => (string)($h['code'] ?? ''), 'title' => (string)($h['title'] ?? ''), 'detail' => (string)($h['detail'] ?? '')];
                }
                $skipped[] = [
                    'id' => $id,
                    'code' => (string)($gate['code'] ?? 'license_gate_blocked'),
                    'message' => (string)($gate['message'] ?? '通过闸门拒绝'),
                    'hard_fail_count' => count($hf),
                    'hard_fail' => $hf,
                    'ocr_ok' => (bool)($gate['ocr_ok'] ?? false),
                ];
                continue;
            }
            try {
                $res = $this->repository->approve($adminId, $account, $id, []);
                $success[] = ['id' => $id, 'mer_id' => (int)($res['mer_id'] ?? 0), 'already' => (bool)($res['already'] ?? false), 'license_gate' => LicenseConsistencyService::gateSummary($gate)];
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => $e->getMessage()];
            }
        }
        $data = ['total' => count($ids), 'success' => $success, 'failed' => $failed, 'skipped' => $skipped];
        $this->oplog('batch_approve', 0, '批量通过 ids=' . implode(',', $ids), $data);
        return app('json')->success('批量审核完成', $data);
    }

    /** 驳回：原因必填 ≥4 字，商户端可见并可重新提交 */
    public function reject()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->reject((int)$this->request->adminId(), $this->adminAccount(), $id, $reason);
        $ai = $this->recordAiDecision($id, 'reject');
        $this->oplog('reject', $id, $reason, $this->withAi($data, $ai));
        return app('json')->success($data['message'] ?? '已驳回', $data);
    }

    /** 退回补件：指定阶段 + 缺项 + 说明（≥4 字） */
    public function sendBack()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $stage = (int)$this->request->param('stage', 0);
        $reason = (string)$this->request->param('reason', '');
        $items = $this->request->param('items', []);
        if (is_string($items)) {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : ($items !== '' ? explode(',', $items) : []);
        }
        $data = $this->repository->sendBack(
            (int)$this->request->adminId(),
            $this->adminAccount(),
            $id,
            $stage,
            $reason,
            (array)$items
        );
        $ai = $this->recordAiDecision($id, 'return');
        $this->oplog('return', $id, $reason, $this->withAi($data, $ai));
        return app('json')->success($data['message'] ?? '已退回补件', $data);
    }

    /** 导出：按当前筛选返回最多 3000 条（前端拼 CSV） */
    public function export()
    {
        $where = [
            'status' => (string)$this->request->param('status', ''),
            'keyword' => (string)$this->request->param('keyword', ''),
            'grade' => (string)$this->request->param('grade', ''),
            'region' => (string)$this->request->param('region', ''),
            'stage' => (string)$this->request->param('stage', ''),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
            'overdue' => (int)$this->request->param('overdue', 0),
        ];
        $slaHours = (int)$this->request->param('sla_hours', 0);
        $data = $this->repository->export($where, $slaHours);
        $this->oplog('export', 0, '导出入驻申请 ' . (int)$data['count'] . ' 条', ['count' => (int)$data['count']]);
        return app('json')->success($data);
    }

    /** 删除入驻申请（软删；记录保留可恢复；已开通商户不受影响；权限节点 meishida/beta-apply/delete） */
    public function delete()
    {
        $id = (int)$this->request->param('id', 0);
        if ($id <= 0) return app('json')->fail('缺少申请ID');
        $reason = (string)$this->request->param('reason', '');
        $data = $this->repository->delete((int)$this->request->adminId(), $this->adminAccount(), $id, $reason);
        $this->oplog('delete', $id, $reason, $data);
        return app('json')->success($data['message'] ?? '已删除', $data);
    }

    // ---------------------------------------------------------------- helpers

    /** 执照 OCR 一致性（detail 展示/通过闸门共用；只读、不写业务表；失败降级为 ocr_ok=false） */
    private function licenseCheck(array $detail): array
    {
        try {
            $eval = app()->make(LicenseConsistencyService::class)->evaluate($detail);
            return [
                'ocr_ok' => (bool)($eval['ocr_ok'] ?? false),
                'hard_fail' => $eval['hard_fail'] ?? [],
                'consistency' => $eval['consistency'] ?? [],
                'hard_fail_count' => count($eval['hard_fail'] ?? []),
                'license_checked' => (bool)($eval['license_checked'] ?? false),
                'ocr_error' => (string)($eval['license_ocr']['error'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return ['ocr_ok' => false, 'hard_fail' => [], 'consistency' => [], 'hard_fail_count' => 0, 'license_checked' => false, 'ocr_error' => '执照核验异常'];
        }
    }

    /** 通过闸门（approve/batchApprove）：hard_fail 非空拒绝；OCR 未核对需 license_checked=1；超管 override 默认关闭 */
    private function licenseGate(int $id, bool $licenseChecked): array
    {
        try {
            $detail = $this->repository->detail($id);
        } catch (\Throwable $e) {
            return ['allowed' => false, 'code' => 'not_found', 'message' => '入驻申请不存在', 'hard_fail' => [], 'consistency' => [], 'ocr_ok' => false, 'license_checked' => false, 'hard_override' => false];
        }
        $isSuper = false;
        try {
            $admin = $this->request->adminInfo();
            $isSuper = ((int)($admin->level ?? 1) === 0);
        } catch (\Throwable $e) {
        }
        try {
            return app()->make(LicenseConsistencyService::class)->gateApprove($detail, [
                'license_checked' => $licenseChecked,
                'is_super' => $isSuper,
            ]);
        } catch (\Throwable $e) {
            return ['allowed' => false, 'code' => 'license_gate_error', 'message' => '执照一致性核验异常，请稍后重试或先人工核对', 'hard_fail' => [], 'consistency' => [], 'ocr_ok' => false, 'license_checked' => $licenseChecked, 'hard_override' => false];
        }
    }

    /** 详情附带 AI 元信息（失败不影响详情） */
    private function aiMeta(): array
    {
        try {
            return app()->make(AiAssistService::class)->meta();
        } catch (\Throwable $e) {
            return [
                'enabled' => false, 'can_use' => false, 'degraded_available' => true,
                'disclaimer' => '', 'prompt_version' => '', 'rule_version' => '', 'template_version' => '',
            ];
        }
    }

    /** 读取可选 AI 采纳参数（全可选；缺省时后端行为与现状完全一致） */
    private function aiParams(): array
    {
        $assistId = trim((string)$this->request->param('ai_assist_id', ''));
        if ($assistId !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,36}$/', $assistId)) $assistId = '';
        $script = (string)$this->request->param('script_used', '');
        if (!in_array($script, ['pass', 'return', 'reject'], true)) $script = '';
        return [
            'ai_assist_id' => $assistId,
            'script_used' => $script,
            'script_edited' => (int)$this->request->param('script_edited', 0) ? 1 : 0,
            'override_reason' => mb_substr(trim((string)$this->request->param('override_reason', '')), 0, 200),
        ];
    }

    /** 审核成功后回填 AI 采纳（失败不阻断审核主流程） */
    private function recordAiDecision(int $applyId, string $finalAction): array
    {
        $params = $this->aiParams();
        try {
            return app()->make(AiAssistService::class)->recordDecision(
                $applyId,
                (int)$this->request->adminId(),
                $this->adminAccount(),
                $finalAction,
                $params
            );
        } catch (\Throwable $e) {
            return ['updated' => false];
        }
    }

    /** 把采纳结果并入既有审核操作日志（after_json）；不影响接口返回 */
    private function withAi(array $data, array $ai): array
    {
        if (!empty($ai['updated'])) {
            $data['ai_assist_id'] = (string)($ai['assist_id'] ?? '');
            $data['ai_adopted'] = (int)($ai['adopted'] ?? -1);
            $data['ai_verdict'] = (string)($ai['ai_verdict'] ?? '');
            $data['ai_script_used'] = (string)($ai['script_used'] ?? '');
            $data['ai_script_edited'] = (int)($ai['script_edited'] ?? 0);
        } elseif (!empty($ai['reason'])) {
            $data['ai_record'] = (string)$ai['reason'];
        }
        return $data;
    }

    private function adminAccount(): string
    {
        $admin = $this->request->adminInfo();
        return (string)($admin['account'] ?? 'admin');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        try {
            app()->make(OperationLogRepository::class)->record(
                (int)$this->request->adminId(),
                $this->adminAccount(),
                'beta_apply',
                $action,
                $targetId,
                $remark,
                $after
            );
        } catch (\Throwable $e) {
        }
    }
}
