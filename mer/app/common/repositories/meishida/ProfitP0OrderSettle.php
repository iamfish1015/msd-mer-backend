<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T2：订单结算（比例快照 + 成本口径 + 尾差归平台）
// |
// | 本类只被 ProfitLineOrderSettle::settle() 在开关 `profit.p0_rate_snapshot_enabled=1`
// | 且 plan.mode='new' 时调用；开关关闭 / legacy 商户 → 立即返回 mode_not_p0，
// | 由原 V4.1 路径继续处理（原路径逐字节不变，可随时关开关回退）。
// |
// | 与 V4.1 的差异（全部来自老板拍板）：
// |   ① 比例来源：profit_rate_version（取订单成交时刻「当时生效版本」），不再读 plan/line 现值；
// |   ② 成本口径：G = 实付 − 供货快照 − 运费 − 打包 − 退款冲销，缺失成本 degraded 不补 0；
// |   ③ 取整：三方各自四舍五入到分，尾差归平台（is_rounding=1）；
// |   ④ 落库：order_profit 3 个新列 + profit_snapshot_item 4 个新列（每行都写版本）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\facade\Log;

class ProfitP0OrderSettle
{
    /** P0 结算开关（配置表直读：Swoole 常驻进程下改配置下一单即生效；缺行=关闭） */
    public const SWITCH_KEY = 'profit.p0_rate_snapshot_enabled';

    public const CALC_VERSION = 'p0';

    /** 订单级 degraded / pending_verify 原因映射（03 §1.10） */
    public const PENDING_REASON_BY_DEGRADED = [
        ProfitCostCaliberRepository::DEGRADED_DELIVERY_MISSING => 'cost_missing',
        ProfitCostCaliberRepository::DEGRADED_PACKING_MISSING => 'cost_missing',
        ProfitCostCaliberRepository::DEGRADED_COST_UNCONFIRMED => 'cost_missing',
        'rate_version_missing' => 'rate_version_missing',
        'rate_sum_invalid' => 'rate_version_missing',
    ];

    /** @var ProfitRateVersionRepository */
    private $rateRepo;
    /** @var ProfitCostCaliberRepository */
    private $costRepo;
    /** @var ProfitLineRepository */
    private $lineRepo;

    public function __construct(
        ?ProfitRateVersionRepository $rateRepo = null,
        ?ProfitCostCaliberRepository $costRepo = null,
        ?ProfitLineRepository $lineRepo = null
    ) {
        $this->rateRepo = $rateRepo ?: new ProfitRateVersionRepository();
        $this->costRepo = $costRepo ?: new ProfitCostCaliberRepository();
        $this->lineRepo = $lineRepo ?: new ProfitLineRepository();
    }

    /** 开关：profit.p0_rate_snapshot_enabled=1（status=1）才启用 */
    public function enabled(): bool
    {
        try {
            $row = Db::name('meishida_commission_config')
                ->where('config_key', self::SWITCH_KEY)->where('status', 1)->find();
            if (!$row) return false;
            return (string)$row['value'] === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function now(): string
    {
        return ProfitLineRules::now();
    }

    /** 订单成交时刻（比例快照的判定基准；精确到秒） */
    public function orderTime(array $order): string
    {
        foreach (['pay_time', 'create_time'] as $key) {
            $v = (string)($order[$key] ?? '');
            if ($v !== '' && $v !== '0000-00-00 00:00:00') {
                return $this->rateRepo->normalizeTime($v);
            }
        }
        return $this->now();
    }

    /**
     * P0 结算入口
     * @return array 结构与 ProfitLineOrderSettle::settle() 对齐（status=saved/skipped/mode_not_p0/disabled）
     */
    public function settle(array $order, array $opts = []): array
    {
        if (!$this->enabled() && empty($opts['force'])) {
            return ['status' => 'disabled', 'created' => false, 'skipped' => true,
                'message' => 'P0 比例快照未启用（' . self::SWITCH_KEY . '=0）'];
        }
        $orderId = (int)($order['order_id'] ?? 0);
        $merId = (int)($order['mer_id'] ?? 0);
        if ($orderId <= 0 || $merId <= 0) {
            throw ProfitLineException::fail('P0_PARAM_INVALID', '订单缺少 order_id / mer_id', 400);
        }
        $plan = $this->lineRepo->getPlan($merId);
        if ((string)$plan['mode'] !== 'new') {
            // 旧规则商户不适用比例版本模型：交回 V4.1 legacy 分支
            return ['status' => 'mode_not_p0', 'created' => false, 'skipped' => true,
                'order_id' => $orderId, 'mer_id' => $merId, 'mode' => (string)$plan['mode']];
        }
        $bizKey = 'o:' . $orderId;
        $exist = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('biz_key', $bizKey)->find();
        if ($exist) {
            return ['status' => 'skipped', 'created' => false, 'skipped' => true, 'order_id' => $orderId,
                'profit_id' => (int)$exist['id'], 'snapshot' => $this->normalizeSnapshot($exist)];
        }

        $isTest = !empty($opts['is_test']) || !empty($order['is_test']);
        if (!$isTest && isset($opts['test_order_ids']) && in_array($orderId, array_map('intval', (array)$opts['test_order_ids']), true)) {
            $isTest = true;
        }
        $orderTime = $this->orderTime($order);
        $degraded = [];

        // ---------- ① 归因（与 V4.1 同一口径：只读订单直接归因，不回落 invite_bind） ----------
        $distUid = (int)($order['distributor_uid'] ?? 0);
        $attrSource = 'order';
        if ($distUid <= 0 && (int)($order['msd_acq_role'] ?? 0) === 2) {
            $distUid = (int)($order['msd_acq_uid'] ?? 0);
            $attrSource = 'msd_acq';
        }
        if ($distUid <= 0) {
            $attrSource = 'none';
        } else {
            $isStoreDist = $this->lineRepo->isStoreDistributor($merId, $distUid);
            if (!$isStoreDist) {
                $degraded[] = 'distributor_not_bound';
            }
        }

        // ---------- ② 归属合作线（只认 status=1 的生效线） ----------
        $lineRow = null;
        $lineType = 'natural';
        $lineId = 0;
        $lineStatus = ProfitLineRules::LINE_STATUS_NATURAL;
        if ($distUid > 0) {
            $lineRow = $this->findActiveLine($merId, $distUid);
            if ($lineRow !== null) {
                $lineId = (int)$lineRow['line_id'];
                $lineType = (string)($lineRow['line_type'] ?? 'distributor');
                $lineStatus = ProfitLineRules::LINE_STATUS_MATCHED;
            } else {
                $lineStatus = in_array('distributor_not_bound', $degraded, true)
                    ? ProfitLineRules::LINE_STATUS_NOT_BOUND
                    : ProfitLineRules::LINE_STATUS_LINE_MISSING;
                $degraded[] = in_array('distributor_not_bound', $degraded, true)
                    ? 'distributor_not_bound' : 'line_missing';
            }
        }

        // ---------- ③ 比例：取「当时生效版本」（禁止当前方案反查） ----------
        $naturalVersion = $this->rateRepo->resolveNatural($merId, $orderTime);
        $lineVersion = null;
        if ($lineId > 0) {
            $lineVersion = $this->rateRepo->resolveLine($merId, $lineId, $orderTime, $lineType);
        }
        $rateVersionId = 0;
        $rateEffectiveAt = null;
        $pRate = 0.0;
        $lRate = 0.0;
        $mRate = 0.0;
        if ($lineId > 0) {
            if ($lineVersion !== null) {
                $rateVersionId = (int)$lineVersion['rate_version_id'];
                $rateEffectiveAt = (string)$lineVersion['effective_at'];
                $pRate = (float)$lineVersion['platform_rate'];
                $lRate = (float)$lineVersion['line_rate'];
                $mRate = (float)$lineVersion['merchant_rate'];
            } else {
                // 线在但该时刻无版本 → 用线当前列兜底 + 降级（不静默）
                $degraded[] = 'rate_version_missing';
                $pRate = round((float)$lineRow['platform_rate'], 2);
                $lRate = round((float)$lineRow['distributor_rate'], 2);
                $mRate = round(100 - $pRate - $lRate, 2);
            }
        } else {
            if ($naturalVersion !== null) {
                $rateVersionId = (int)$naturalVersion['rate_version_id'];
                $rateEffectiveAt = (string)$naturalVersion['effective_at'];
                $pRate = (float)$naturalVersion['platform_rate'];
                $lRate = 0.0;
                $mRate = (float)$naturalVersion['merchant_rate'];
            } else {
                $degraded[] = 'rate_version_missing';
                $pRate = round((float)$plan['base_platform_rate'], 2);
                $lRate = 0.0;
                $mRate = round(100 - $pRate, 2);
            }
        }

        // ---------- ④ 成本口径（供货 + 运费 + 打包 + 退款冲销），缺失 degraded 不补 0 ----------
        $settleAmount = isset($opts['settle_amount'])
            ? round((float)$opts['settle_amount'], 2)
            : round((float)($order['pay_price'] ?? 0) - (float)($order['pay_postage'] ?? 0), 2);
        $supply = array_key_exists('cost_amount', $opts) && $opts['cost_amount'] !== null
            ? round((float)$opts['cost_amount'], 2)
            : round((float)($order['cost'] ?? 0), 2);
        $caliber = $this->costRepo->resolve($orderId, ['supply' => $supply]);
        $grossInfo = $this->costRepo->gross(ProfitLineRules::toCents($settleAmount), $caliber);
        $grossCents = (int)$grossInfo['gross_cents'];
        $degraded = array_values(array_unique(array_merge($degraded, $grossInfo['degraded'])));

        // ---------- ⑤ 取整：三方四舍五入到分，尾差归平台 ----------
        $split = ProfitRounding::split($grossCents, $pRate, $lRate, $mRate);
        $degraded = array_values(array_unique(array_merge($degraded, $split['degraded'])));
        $pCents = (int)$split['platform_cents'];
        $lCents = (int)$split['line_cents'];
        $mCents = (int)$split['merchant_cents'];
        $roundingCents = (int)$split['rounding_cents'];

        // 负毛利：角色数额记 0、商户承担（沿用 V4.1 保护）
        $pending = 0;
        $pendingReason = '';
        if ($grossCents < 0) {
            $pending = 1;
            $pendingReason = 'negative_profit';
        }
        foreach ($degraded as $code) {
            if (!empty(self::PENDING_REASON_BY_DEGRADED[$code])) {
                $pending = 1;
                if ($pendingReason === '') {
                    $pendingReason = self::PENDING_REASON_BY_DEGRADED[$code];
                }
            }
        }
        if ($degraded) {
            // 成本/比例降级也必须进待核对（不做静默通过）
            $pending = 1;
            if ($pendingReason === '') {
                $pendingReason = $degraded[0];
            }
        }

        $pFee = ProfitLineRules::fromCents($pCents);
        $lFee = ProfitLineRules::fromCents($lCents);
        $mGross = ProfitLineRules::fromCents($mCents);
        $gross = ProfitLineRules::fromCents($grossCents);
        $staffUid = $lineType === 'sales' ? (int)($lineRow['staff_id'] ?? 0) : 0;

        // ---------- ⑥ 快照结构 ----------
        $rateSnapshot = $this->rateRepo->buildOrderSnapshot($naturalVersion, $lineVersion, [
            'mode' => 'new',
            'line_id' => $lineId,
            'line_type' => $lineType,
            'version' => $rateVersionId,
            'legacy' => 0,
            'degraded' => $degraded,
            'rounding' => ['cents' => $roundingCents, 'is_rounding' => (int)$split['is_rounding'], 'owner' => 'platform'],
        ]);
        $rateSnapshotJson = $this->rateRepo->encodeSnapshot($rateSnapshot, 512);
        $ruleSnapshot = [
            'calc_version' => self::CALC_VERSION,
            'mode' => 'new',
            'rate' => $rateSnapshot,
            'attribution' => ['uid' => $distUid, 'source' => $attrSource, 'line_status' => $lineStatus],
            'gross' => [
                'settle_amount' => $settleAmount,
                'cost_supply' => round($supply, 2),
                'cost_delivery' => $caliber['delivery'],
                'cost_packing' => $caliber['packing'],
                'refund' => $caliber['refund'],
                'gross_profit' => $gross,
                'complete' => (bool)$caliber['complete'],
                'degraded' => $degraded,
            ],
            'rounding' => ['cents' => $roundingCents, 'is_rounding' => (int)$split['is_rounding'], 'owner' => 'platform'],
            'pending_verify' => ['flag' => $pending, 'reason' => $pendingReason],
            'is_test' => $isTest,
            'settled_at' => $this->now(),
        ];
        $distribute = [
            'calc_version' => self::CALC_VERSION,
            'rule_mode' => 'new',
            'line' => $lineRow ? [
                'line_id' => $lineId,
                'line_type' => $lineType,
                'distributor_uid' => (int)($lineRow['distributor_uid'] ?? 0),
                'staff_id' => (int)($lineRow['staff_id'] ?? 0),
                'distributor_name' => (string)($lineRow['distributor_name'] ?? ''),
                'platform_rate' => $pRate,
                'line_rate' => $lRate,
                'merchant_rate' => $mRate,
                'rate_version' => $rateVersionId,
            ] : null,
            'natural' => $naturalVersion ? [
                'rate_version' => (int)$naturalVersion['rate_version_id'],
                'platform_rate' => (float)$naturalVersion['platform_rate'],
                'line_rate' => (float)$naturalVersion['line_rate'],
                'merchant_rate' => (float)$naturalVersion['merchant_rate'],
                'effective_at' => (string)$naturalVersion['effective_at'],
            ] : null,
            'platform' => ['rate' => $pRate, 'fee' => $pFee, 'cents' => $pCents],
            'line_fee' => ['line_type' => $lineType, 'rate' => $lRate, 'fee' => $lFee, 'cents' => $lCents],
            'distributor' => ['uid' => $distUid, 'name' => (string)($lineRow['distributor_name'] ?? ''),
                'rate' => $lRate, 'fee' => $lFee, 'source' => $attrSource],
            'merchant' => ['rate' => $mRate, 'gross' => $mGross, 'cents' => $mCents],
            'rounding' => ['cents' => $roundingCents, 'owner' => 'platform', 'is_rounding' => (int)$split['is_rounding']],
            'pending_verify' => ['flag' => $pending, 'reason' => $pendingReason],
            'rate_version' => $rateVersionId,
            'rate_effective_at' => $rateEffectiveAt,
            'degraded' => $degraded,
        ];
        $hash = md5(json_encode([
            'order_id' => $orderId, 'mer_id' => $merId, 'line_id' => $lineId, 'line_type' => $lineType,
            'rate_version' => $rateVersionId, 'p' => $pRate, 'l' => $lRate, 'm' => $mRate,
            'g' => $gross, 'pf' => $pFee, 'lf' => $lFee, 'mg' => $mGross,
            'rounding' => $roundingCents, 'degraded' => $degraded, 'pending' => $pending,
        ], JSON_UNESCAPED_UNICODE));
        $now = $this->now();
        $row = [
            'order_id' => $orderId,
            'group_order_id' => (int)($order['group_order_id'] ?? 0),
            'mer_id' => $merId,
            'buyer_uid' => (int)($order['uid'] ?? 0),
            'staff_uid' => $staffUid,
            'settle_amount' => $settleAmount,
            'cost_amount' => round($supply, 2),
            'cost_module_amount' => ProfitLineRules::fromCents(
                ProfitLineRules::toCents($caliber['delivery'] ?? 0) + ProfitLineRules::toCents($caliber['packing'] ?? 0)
            ),
            'cost_module_json' => $this->costRepo->caliberJson($caliber, $grossInfo),
            'profit_amount' => $gross,
            'distribute_json' => $this->lineRepo->encodeJson($distribute),
            'rule_snapshot_json' => $this->lineRepo->encodeJson($ruleSnapshot),
            'calc_version' => self::CALC_VERSION,
            'snapshot_hash' => $hash,
            'lines_json' => '',
            'merchant_amount' => $mGross,
            'rule_id' => 0,
            'rule_set_id' => 0,
            'rule_set_version' => 0,
            'status' => 1,
            'biz_key' => $bizKey,
            'rule_mode' => 'new',
            'line_id' => $lineId,
            'line_status' => $lineStatus,
            'distributor_uid' => $distUid,
            'distributor_name' => (string)($lineRow['distributor_name'] ?? ''),
            'platform_rate' => $pRate,
            'distributor_rate' => $lRate,
            'merchant_rate' => $mRate,
            'rate_version' => $rateVersionId,
            'rate_effective_at' => $rateEffectiveAt,
            'rate_snapshot_json' => $rateSnapshotJson,
            'platform_fee' => $pFee,
            'distributor_fee' => $lFee,
            'merchant_gross' => $mGross,
            'distributor_attr_source' => $attrSource,
            'pending_verify' => $pending,
            'pending_verify_reason' => $pendingReason,
            'pending_verify_handled' => 0,
            'pending_verify_handled_by' => 0,
            'pending_verify_handled_at' => null,
            'pending_verify_action' => '',
            'pending_verify_remark' => '',
            'is_test' => $isTest ? 1 : 0,
            'create_time' => $now,
            'update_time' => $now,
        ];

        // 只算不写库（演练/对拍）
        if (!empty($opts['dry_run'])) {
            return [
                'status' => 'dry_run', 'created' => false, 'skipped' => false, 'order_id' => $orderId,
                'snapshot' => $this->normalizeSnapshot(array_merge(['id' => 0], $row)),
                'rate' => $rateSnapshot, 'rounding' => $split, 'degraded' => $degraded,
                'gross' => $gross, 'is_test' => $isTest,
            ];
        }

        try {
            $profitId = (int)Db::name(ProfitLineRepository::ORDER_PROFIT)->insertGetId($row);
        } catch (\Throwable $e) {
            if (ProfitLineRules::isDuplicateKey($e)) {
                $existRow = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('biz_key', $bizKey)->find();
                if ($existRow) {
                    return ['status' => 'skipped', 'created' => false, 'skipped' => true,
                        'order_id' => $orderId, 'profit_id' => (int)$existRow['id'],
                        'snapshot' => $this->normalizeSnapshot($existRow)];
                }
            }
            throw $e;
        }

        // ---------- ⑦ 明细行（每行带 rate_version / rate_effective_at / line_id / line_type） ----------
        $itemRows = $this->buildItemRows($profitId, $orderId, $merId, $bizKey, $now, [
            'gross' => $gross, 'gross_cents' => $grossCents,
            'line_id' => $lineId, 'line_type' => $lineType, 'line_id_type' => $lineType,
            'rate_version' => $rateVersionId, 'rate_effective_at' => $rateEffectiveAt,
            'p_rate' => $pRate, 'l_rate' => $lRate, 'm_rate' => $mRate,
            'p_cents' => $pCents, 'l_cents' => $lCents, 'm_cents' => $mCents,
            'rounding_cents' => $roundingCents, 'is_rounding' => (int)$split['is_rounding'],
            'dist_uid' => $distUid, 'dist_name' => (string)($lineRow['distributor_name'] ?? ''),
            'staff_uid' => $staffUid,
        ]);
        if ($itemRows) {
            Db::name(ProfitSnapshotRepository::ITEM_TABLE)->insertAll($itemRows);
        }

        return [
            'status' => 'saved',
            'created' => true,
            'skipped' => false,
            'order_id' => $orderId,
            'profit_id' => $profitId,
            'item_count' => count($itemRows),
            'snapshot' => $this->normalizeSnapshot(array_merge(['id' => $profitId], $row)),
            'rate' => $rateSnapshot,
            'rounding' => $split,
            'degraded' => $degraded,
            'gross' => $gross,
            'is_test' => $isTest,
        ];
    }

    /** 生效线（status=1，且有效期覆盖订单时刻；按 distributor_uid 命中） */
    private function findActiveLine(int $merId, int $distUid): ?array
    {
        foreach ($this->lineRepo->getActiveLines($merId) as $line) {
            if ((int)$line['distributor_uid'] === $distUid) {
                return $line;
            }
        }
        return null;
    }

    /**
     * 明细行（平台 / 合作线 / 商户；尾差已并入平台行并打 is_rounding）
     * 注意：snapshot_item 是「逐受益方」明细，不是账单行；账单行由 ProfitBillDraftRepository 生成。
     */
    public function buildItemRows(int $profitId, int $orderId, int $merId, string $bizKey, string $now, array $ctx): array
    {
        $rows = [];
        $base = round((float)($ctx['gross'] ?? 0), 2);
        $common = [
            'profit_id' => $profitId,
            'order_id' => $orderId,
            'mer_id' => $merId,
            'line_id' => (int)($ctx['line_id'] ?? 0),
            'line_type' => (string)($ctx['line_type'] ?? 'natural'),
            'rate_version' => (int)($ctx['rate_version'] ?? 0),
            'rate_effective_at' => $ctx['rate_effective_at'] ?? null,
            'tier_id' => 0,
            'rule_id' => 0,
            'rule_scope' => '',
            'is_capped' => 0,
            'status' => 1,
            'reversal_of' => 0,
            'biz_key' => mb_substr($bizKey, 0, 64),
            'create_time' => $now,
        ];
        // 平台行（含尾差）
        $rows[] = array_merge($common, [
            'segment' => 'platform',
            'subject_type' => 'platform',
            'subject_id' => '0',
            'role_key' => 'platform',
            'role_name' => '平台',
            'calc_type' => 'fixed_ratio',
            'value_base' => 'pool',
            'ratio' => number_format((float)($ctx['p_rate'] ?? 0), 4, '.', ''),
            'base_amount' => number_format($base, 2, '.', ''),
            'amount' => number_format(ProfitLineRules::fromCents((int)($ctx['p_cents'] ?? 0)), 2, '.', ''),
            'rule_source' => (int)($ctx['is_rounding'] ?? 0) === 1 ? 'rounding' : 'rate',
        ]);
        // 合作线行（职人/业务员）
        if ((int)($ctx['line_id'] ?? 0) > 0) {
            $roleKey = (string)($ctx['line_type'] ?? '') === 'sales' ? 'merchant_staff' : 'distributor';
            $uid = (int)($ctx['line_type'] ?? '') === 'sales'
                ? (int)($ctx['staff_uid'] ?? 0)
                : (int)($ctx['dist_uid'] ?? 0);
            $name = (string)($ctx['line_type'] ?? '') === 'sales' ? '业务员' : (string)($ctx['dist_name'] ?? '职人');
            $rows[] = array_merge($common, [
                'segment' => 'channel',
                'subject_type' => 'user',
                'subject_id' => (string)$uid,
                'role_key' => $roleKey,
                'role_name' => mb_substr($name !== '' ? $name : '职人', 0, 32),
                'calc_type' => 'fixed_ratio',
                'value_base' => 'pool',
                'ratio' => number_format((float)($ctx['l_rate'] ?? 0), 4, '.', ''),
                'base_amount' => number_format($base, 2, '.', ''),
                'amount' => number_format(ProfitLineRules::fromCents((int)($ctx['l_cents'] ?? 0)), 2, '.', ''),
                'rule_source' => 'rate',
            ]);
        }
        // 商户行（毛利留存）
        $rows[] = array_merge($common, [
            'segment' => 'merchant',
            'subject_type' => 'merchant',
            'subject_id' => (string)$merId,
            'role_key' => 'merchant',
            'role_name' => '商户',
            'calc_type' => 'remainder',
            'value_base' => 'remainder',
            'ratio' => number_format((float)($ctx['m_rate'] ?? 0), 4, '.', ''),
            'base_amount' => number_format($base, 2, '.', ''),
            'amount' => number_format(ProfitLineRules::fromCents((int)($ctx['m_cents'] ?? 0)), 2, '.', ''),
            'rule_source' => 'rate',
        ]);
        return $rows;
    }

    /** 快照行归一化（供返回/账单复用；含 4 个比例快照字段） */
    public function normalizeSnapshot(array $row): array
    {
        $source = ProfitLineRules::sourceInfo($row);
        $rateSnapshot = [];
        $raw = (string)($row['rate_snapshot_json'] ?? '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $rateSnapshot = $decoded;
        }
        return [
            'profit_id' => (int)($row['id'] ?? 0),
            'order_id' => (int)($row['order_id'] ?? 0),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'settle_amount' => ProfitLineRules::money($row['settle_amount'] ?? 0),
            'cost_amount' => ProfitLineRules::money($row['cost_amount'] ?? 0),
            'cost_module_amount' => ProfitLineRules::money($row['cost_module_amount'] ?? 0),
            'profit_amount' => ProfitLineRules::money($row['profit_amount'] ?? 0),
            'rule_mode' => (string)($row['rule_mode'] ?? ''),
            'line_id' => (int)($row['line_id'] ?? 0),
            'line_status' => (string)($row['line_status'] ?? ''),
            'line_status_text' => ProfitLineRules::LINE_STATUS_TEXT[$row['line_status'] ?? ''] ?? '',
            'distributor_uid' => (int)($row['distributor_uid'] ?? 0),
            'distributor_name' => (string)($row['distributor_name'] ?? ''),
            'rate_version' => (int)($row['rate_version'] ?? 0),
            'rate_effective_at' => $row['rate_effective_at'] ?? null,
            'rate_snapshot' => $rateSnapshot,
            'platform_rate' => ProfitLineRules::rateNum($row['platform_rate'] ?? 0),
            'distributor_rate' => ProfitLineRules::rateNum($row['distributor_rate'] ?? 0),
            'merchant_rate' => ProfitLineRules::rateNum($row['merchant_rate'] ?? 0),
            'platform_fee' => ProfitLineRules::money($row['platform_fee'] ?? 0),
            'distributor_fee' => ProfitLineRules::money($row['distributor_fee'] ?? 0),
            'merchant_gross' => ProfitLineRules::money($row['merchant_gross'] ?? 0),
            'staff_uid' => (int)($row['staff_uid'] ?? 0),
            'pending_verify' => (int)($row['pending_verify'] ?? 0),
            'pending_verify_reason' => (string)($row['pending_verify_reason'] ?? ''),
            'pending_verify_reason_text' => ProfitLineRules::PENDING_REASON_TEXT[$row['pending_verify_reason'] ?? ''] ?? '',
            'is_test' => (int)($row['is_test'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
            'calc_version' => (string)($row['calc_version'] ?? ''),
            'snapshot_hash' => (string)($row['snapshot_hash'] ?? ''),
            'legacy' => (int)($row['rate_version'] ?? 0) === 0 ? 1 : 0,
            'line_source_type' => $source['type'],
            'line_source_text' => $source['text'],
            'create_time' => $row['create_time'] ?? null,
            'update_time' => $row['update_time'] ?? null,
        ];
    }

    /** 订单快照详情（含明细行 + 比例版本 + 尾差） */
    public function detail(int $orderId): array
    {
        $row = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)
            ->order('id desc')->find();
        if (!$row) {
            throw ProfitLineException::fail('P0_NOT_FOUND', '暂无该订单分润快照', 404);
        }
        $snap = $this->normalizeSnapshot($row);
        $snap['items'] = [];
        try {
            $snap['items'] = Db::name('meishida_profit_snapshot_item')->where('profit_id', (int)$row['id'])
                ->where('status', 1)->order('item_id asc')->select()->toArray();
        } catch (\Throwable $e) {
            $snap['items'] = [];
        }
        $snap['distribute'] = $this->lineRepo->decodeJson($row['distribute_json'] ?? '');
        return $snap;
    }

    /** 日志（降级/异常留痕；不阻断主流程） */
    public function logDegraded(int $orderId, array $degraded): void
    {
        if (!$degraded) return;
        try {
            Log::warning('[profit-p0] order=' . $orderId . ' degraded=' . implode(',', $degraded));
        } catch (\Throwable $e) {
            // 日志失败不影响结算
        }
    }
}
