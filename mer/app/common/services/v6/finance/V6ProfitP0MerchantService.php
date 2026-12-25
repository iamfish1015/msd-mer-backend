<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：商户端服务（我的分润方案 / 平台变更确认 / 账单 / 争议）
// +----------------------------------------------------------------------
// | 铁律（route/m6.php 头注释）：
// |   ① mer_id 只取 token（V6MerchantAuthMiddleware 注入 request->merId()），前端传 mer_id 一律忽略；
// |   ② 主账号（owner）才能申请/确认（profit.line.edit + is_owner），员工整页只读；
// |   ③ 跨商户一律 403 TENANT_MISMATCH / 404 NOT_FOUND（不泄露存在性）；
// |   ④ 变更单创建/提交复用现网 V6ProfitChangeService（不另造一套审批链）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\meishida\ProfitP0OpsRepository;
use app\common\repositories\meishida\ProfitP0QueryRepository;

class V6ProfitP0MerchantService
{
    /** @var ProfitP0QueryRepository */
    private $repo;

    /** @var ProfitP0OpsRepository */
    private $ops;

    public function __construct(ProfitP0QueryRepository $repo, ProfitP0OpsRepository $ops)
    {
        $this->repo = $repo;
        $this->ops = $ops;
    }

    /** GET /m6/api/profit/plan */
    public function plan(int $merId, array $ctx): array
    {
        $plan = $this->repo->merchantPlan($merId);
        $degraded = [];
        $planRow = \think\facade\Db::name('meishida_profit_plan')->where('mer_id', $merId)->find();
        if (!$planRow) $degraded[] = 'merchant_plan_missing';
        if ($plan['natural'] === null) $degraded[] = 'rate_version_missing';
        if ($plan['pending_change'] !== null) $degraded[] = 'change_pending_exists';
        $plan['is_owner'] = !empty($ctx['is_owner']);
        $plan['can_apply'] = !empty($ctx['is_owner']);
        $plan['effective_rule_text'] = '立即生效只影响新订单；已成交订单按比例快照结算，不追溯';
        // 老板 2026-12-21 拍板（决策链 D-20261220-25）：平台/联盟分润比例【商户端只读】，由平台设置
        $plan['platform_rate_readonly'] = true;
        $plan['platform_rate_readonly_tip'] = '平台分润比例由平台设置，商户端只读；如需调整请联系平台';
        $plan['apply_placeholder'] = [
            'enabled' => !empty($ctx['is_owner']),
            'reason' => 'P0 阶段品牌只可申请「加线 / 改职人比例 / 停线」；平台分润比例品牌端只读，由平台设置',
            'api' => 'POST /m6/api/profit/plan/apply',
            'allowed_change_types' => ['line_create', 'line_update', 'line_delete'],
            'denied_change_types' => ['rate'],
        ];
        $plan['caliber'] = ProfitP0Caliber::block();
        return $this->ok($plan, $degraded);
    }

    /**
     * POST /m6/api/profit/plan/apply —— 商户申请（生成变更单并提交，等平台审批）
     * 口径（老板 2026-12-21 拍板，决策链 D-20261220-25；作废 19:22「商户可自定义」）：
     *   平台/联盟分润比例【商户端只读】，由平台设置（平台可设 10%–70%）；商户只能申请「加线 / 改职人比例 / 停线」。
     *   提交 platform_rate 且与当前生效值不同 → 400 PLATFORM_RATE_READONLY；
     *   与当前值相同 → 忽略入参，变更单仍按当前生效值落库（绝不写商户给的比例）。
     * 决策#6：职人比例变动 >10 个百分点 → needs_super=true（超管 + 商户确认）
     */
    public function planApply(array $in, array $ctx): array
    {
        if (empty($ctx['is_owner'])) {
            throw ProfitP0Caliber::err('PERM_DENIED', '仅店主可发起分润方案申请（员工只读）', 403, '', [
                'missing' => 'profit.line.edit', 'reason' => 'owner_only',
            ]);
        }
        $merId = (int)($ctx['mer_id'] ?? 0);
        $changeType = (string)($in['change_type'] ?? '');
        // 平台/联盟分润比例【商户端只读】（老板 2026-12-21 拍板，决策链 D-20261220-25；作废「商户可自定义」）：
        // 'rate'（申请调平台比例）本入口下线，商户只可申请「加线 / 改职人比例 / 停线」。
        if ($changeType === 'rate') {
            throw ProfitP0Caliber::err('PLATFORM_RATE_READONLY', '平台分润比例由平台设置，品牌端只读；如需调整请联系平台', 400, 'change_type', [
                'platform_rate_readonly' => true,
                'allowed_change_types' => ['line_create', 'line_update', 'line_delete'],
            ]);
        }
        $typeMap = ['line_create' => 'line_create', 'line_update' => 'line_update', 'line_delete' => 'line_delete'];
        if (!isset($typeMap[$changeType])) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'change_type 仅支持 line_create/line_update/line_delete（平台分润比例品牌端只读）', 400, 'change_type');
        }
        $reason = trim((string)($in['reason'] ?? ''));
        if (mb_strlen($reason) < 4) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '申请原因必填（≥4 字）', 400, 'reason');
        }
        // 平台比例只读：当前生效值即唯一合法值（变更单按它落库，不再采信商户入参）
        // currentNatural() 返回 rateVersionView()：主键键名是 rate_version_id（旧代码读 rate_version 恒为空 → 商户申请全部被误拒）
        $nat = $this->repo->currentNatural($merId);
        $natVersionId = $nat ? (int)($nat['rate_version_id'] ?? $nat['rate_version'] ?? 0) : 0;
        if (!$nat || $natVersionId <= 0) {
            throw ProfitP0Caliber::err('RATE_VERSION_MISSING', '未找到当前生效的平台比例版本，请联系平台处理后再申请', 409, 'rate_version');
        }
        $platformRateNow = ProfitP0Caliber::rate($nat['platform_rate']);
        $p = $in['platform_rate'] ?? null;
        if ($p !== null && $p !== '' && abs((float)$p - (float)$nat['platform_rate']) > 1e-9) {
            // 显式拒付（不做静默忽略：否则前端会误以为改成功了）
            throw ProfitP0Caliber::err('PLATFORM_RATE_READONLY', '平台分润比例由平台设置，品牌端只读；如需调整请联系平台', 400, 'platform_rate', [
                'platform_rate_readonly' => true,
                'platform_rate_current' => $platformRateNow,
            ]);
        }
        // 职人/合作线比例仍可申请（属商户自付部分）：区间校验保持不变
        $l = $in['line_rate'] ?? null;
        if ($l !== null && $l !== '') {
            if ((float)$l > ProfitP0Caliber::LINE_MAX || (float)$l < 0) {
                throw ProfitP0Caliber::err('RATE_CAP_EXCEEDED', '合作线比例须在 0–60%', 400, 'line_rate', [
                    'line_rate_max' => ProfitP0Caliber::rate(ProfitP0Caliber::LINE_MAX),
                    'platform_rate_current' => $platformRateNow,
                    'platform_rate_readonly' => true,
                ]);
            }
            $sumRate = (float)$nat['platform_rate'] + (float)$l;
            if ($sumRate > ProfitP0Caliber::SUM_MAX) {
                throw ProfitP0Caliber::err('RATE_CAP_EXCEEDED', '平台（当前 ' . $platformRateNow . '%）+ 合作线合计不得超过 80%', 400, 'line_rate', [
                    'total_rate_max' => ProfitP0Caliber::rate(ProfitP0Caliber::SUM_MAX),
                    'platform_rate_current' => $platformRateNow,
                    'sum_rate' => ProfitP0Caliber::rate($sumRate),
                ]);
            }
        }

        // 进行中变更单互斥（fail-fast，避免进入 Service 再报）
        $pendingChanges = $this->repo->merchantPendingChanges($merId);
        if ($pendingChanges) {
            throw ProfitP0Caliber::err('CHANGE_PENDING_EXISTS', '该品牌已有待审核变更单，请先处理或撤销', 409, 'mer_id', [
                'change_id' => (int)$pendingChanges[0]['change_id'],
                'change_no' => (string)$pendingChanges[0]['change_no'],
            ]);
        }

        $svc = app()->make(V6ProfitChangeService::class);
        // 注意：控制器白名单会把未传参数填成空串，不能用 `??` 判空（'' 不是 null）
        $uidRaw = (string)($in['staff_id'] ?? '');
        if ($uidRaw === '') $uidRaw = (string)($in['distributor_uid'] ?? '');
        $nameRaw = (string)($in['subject_name'] ?? '');
        if ($nameRaw === '') $nameRaw = (string)($in['distributor_name'] ?? '');
        $lineRateRaw = (string)($in['line_rate'] ?? '');
        if ($lineRateRaw === '') $lineRateRaw = (string)($in['distributor_rate'] ?? '');
        $createIn = [
            'type' => $typeMap[$changeType],
            'mer_id' => (string)$merId,
            'target_line_id' => (int)($in['line_id'] ?? 0),
            'line_id' => (int)($in['line_id'] ?? 0),
            'distributor_uid' => (int)$uidRaw,
            'distributor_name' => $nameRaw,
            // 平台比例只读：一律落「当前生效值」，不采信商户入参（老板 2026-12-21 拍板）
            'platform_rate' => $platformRateNow,
            'distributor_rate' => $lineRateRaw,
            'base_platform_rate' => $platformRateNow,
            'reason' => $reason,
            'request_id' => (string)($in['request_id'] ?? ''),
        ];
        try {
            $created = $svc->create($createIn, $ctx);
            $changeId = (int)($created['change']['change_id'] ?? 0);
            if ($changeId <= 0) {
                throw ProfitP0Caliber::err('STATE_CONFLICT', '变更单创建失败', 409, 'change_id');
            }
            $submitted = $svc->submit($changeId, $ctx, false);
        } catch (\app\common\services\v6write\V6WriteException $e) {
            throw ProfitP0Caliber::err($e->getErrorCode(), $e->getMessage(), $e->getHttp(), '', (array)$e->getData());
        }

        $change = (array)($submitted['change'] ?? $created['change'] ?? []);
        // 平台比例已锁定 ⇒ 审批分级只看「职人比例」变动幅度（沿用决策#6 的 >10 个百分点口径）
        $delta = null;
        $targetLineId = (int)($in['line_id'] ?? 0);
        if ($l !== null && $l !== '' && $targetLineId > 0) {
            $planLines = (array)($this->repo->merchantPlan($merId)['lines'] ?? []);
            foreach ($planLines as $lineRow) {
                if ((int)($lineRow['line_id'] ?? 0) === $targetLineId) {
                    $delta = abs((float)$l - (float)($lineRow['line_rate'] ?? 0));
                    break;
                }
            }
        }
        return $this->ok([
            'change' => $change,
            'submitted' => true,
            'needs_super' => ($delta !== null && $delta > 10.0),
            'rate_delta' => $delta === null ? null : ProfitP0Caliber::rate($delta),
            'approve_tip' => '商户申请需平台审批；>10 个百分点需超管审批 + 商户确认（决策#6）',
            'platform_rate_readonly' => true,
            'platform_rate_current' => $platformRateNow,
            'impact_example' => [
                'gross_cents' => 10000,
                'platform_cents' => (int)round(10000 * (float)$nat['platform_rate'] / 100),
                'line_cents' => $l === null || $l === '' ? null : (int)round(10000 * (float)$l / 100),
                'merchant_cents' => ($l === null || $l === '')
                    ? null
                    : 10000 - (int)round(10000 * (float)$nat['platform_rate'] / 100) - (int)round(10000 * (float)$l / 100),
                'note' => '以毛利 G=100.00 元举例；平台比例取当前生效值（品牌端只读），合作线比例按提交值测算；尾差归平台（决策#4）',
            ],
            'caliber' => ProfitP0Caliber::block(),
        ], [], []);
    }

    /** GET /m6/api/profit/change/pending —— 待商户确认的平台变更卡 */
    public function changePending(int $merId): array
    {
        $rows = $this->repo->merchantPendingChanges($merId);
        // 商户自己发起的变更等平台审批，不进「待你确认」；否则店主会对自己提交的单再点同意/拒绝
        $list = array_values(array_filter($rows, static function ($c) {
            $src = strtolower((string)($c['source'] ?? ''));
            $at = strtolower((string)($c['applicant_type'] ?? ''));
            return $src !== 'merchant' && $at !== 'merchant';
        }));
        return $this->ok([
            'list' => $list,
            'total' => count($list),
            'owner_only_tip' => '仅店主可确认（agree/reject/revise）；员工只读；商户自己发起的变更等平台审批，不在此列',
            'caliber' => ProfitP0Caliber::block(),
        ]);
    }

    /** POST /m6/api/profit/change/confirm */
    public function changeConfirm(array $in, array $ctx): array
    {
        if (empty($ctx['is_owner'])) {
            throw ProfitP0Caliber::err('PERM_DENIED', '仅店主可确认平台变更（员工只读）', 403, '', [
                'missing' => 'profit.line.edit', 'reason' => 'owner_only',
            ]);
        }
        $changeId = (int)($in['change_id'] ?? 0);
        if ($changeId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 change_id', 400, 'change_id');
        }
        $res = $this->ops->confirmChange(
            $changeId,
            (int)($ctx['mer_id'] ?? 0),
            (string)($in['action'] ?? ''),
            (string)($in['reason'] ?? ''),
            (int)($ctx['operator_id'] ?? 0)
        );
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    // ==================================================================
    // 账单 / 争议（商户视角）
    // ==================================================================

    public function billList(int $merId, array $in, int $page, int $pageSize): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') $period = date('Y-m');
        $res = $this->repo->merchantBillPage($merId, [
            'period' => $period,
            'status' => (string)($in['status'] ?? ''),
            'rate_version' => (string)($in['rate_version'] ?? ''),
        ], $page, $pageSize);
        $bills = $this->repo->billsOfPeriod($period, ['mer_id' => $merId]);
        $sum = ['bill_count' => 0, 'payable_cents' => 0, 'platform_fee_cents' => 0,
            'line_fee_cents' => 0, 'merchant_net_cents' => 0, 'rounding_cents' => 0];
        $degraded = [];
        foreach ($bills as $b) {
            $sum['bill_count']++;
            $sum['payable_cents'] += ProfitP0Caliber::cents($b['payable_amount']);
            $sum['platform_fee_cents'] += ProfitP0Caliber::cents($b['platform_fee_amount']);
            $sum['line_fee_cents'] += ProfitP0Caliber::cents($b['line_fee_amount']);
            $sum['merchant_net_cents'] += ProfitP0Caliber::cents($b['merchant_net_amount']);
            $sum['rounding_cents'] += ProfitP0Caliber::cents($b['rounding_amount']);
            foreach (array_filter(explode(',', (string)$b['degraded'])) as $d) $degraded[$d] = true;
        }
        return $this->ok([
            'list' => $res['list'],
            'total' => $res['count'],
            'page' => $page,
            'pageSize' => $pageSize,
            'period' => $period,
            'mer_id' => $merId,
            'period_summary' => $sum,
            'disputable' => true,
            'caliber' => ProfitP0Caliber::block(),
        ], array_keys($degraded));
    }

    public function billDetail(int $merId, int $billId): array
    {
        if ($billId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 bill_id', 400, 'bill_id');
        }
        $res = $this->repo->merchantBillDetail($merId, $billId);
        $res['caliber'] = ProfitP0Caliber::block();
        $res['dispute_enabled'] = true;
        $degraded = (array)($res['summary']['degraded'] ?? []);
        return $this->ok($res, $degraded);
    }

    public function disputeCreate(int $merId, array $in): array
    {
        $res = $this->ops->createDispute($in, ['subject_type' => 'merchant', 'subject_id' => (string)$merId]);
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    public function disputeList(int $merId, array $in, int $page, int $pageSize): array
    {
        $res = $this->repo->disputePage([
            'mer_id' => $merId,
            'subject_type' => 'merchant',
            'status' => (string)($in['status'] ?? ''),
            'period' => ProfitP0Caliber::assertPeriod((string)($in['period'] ?? '')),
        ], $page, $pageSize);
        return $this->ok([
            'list' => $res['list'],
            'total' => $res['count'],
            'page' => $page,
            'pageSize' => $pageSize,
            'caliber' => ProfitP0Caliber::block(),
        ]);
    }

    // ==================================================================

    private function ok(array $data, array $degraded = [], array $detail = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => $detail];
    }
}
