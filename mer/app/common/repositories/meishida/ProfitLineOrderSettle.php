<?php
// +----------------------------------------------------------------------
// | 每食达 V4.1 合作线：订单归属线 + 快照 + 分润计算（幂等、不追溯）
// | 触发：支付成功监听 / 命令 msd:profit-line-settle；biz_key='o:订单ID' 唯一键幂等
// | 规则：
// |   1) profit.v4_enabled=0 → 不处理（走现有旧链路，行为不变）
// |   2) plan.mode=legacy → 旧规则（真实旧规则；含 invite_bind 归因）；mode=new → 合作线/自然单
// |   3) new 模式归属：订单显式 distributor_uid → msd_acq_role=2+msd_acq_uid → 无（不回落到
// |      invite_bind/role_binding 兜底，避免自然单错扣）；无匹配线→自然单+待核对
// |   4) 金额分位整数；商户毛利=每单毛利-平台-职人；G<0 → 0/0/G + 待核对 negative_profit
// |   5) 快照写入后不可变；历史订单不因改线/删线/回退/切新而重算
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\ProfitSplitExternalService;
use think\facade\Db;

class ProfitLineOrderSettle
{
    /** @var ProfitLineRepository */
    private $repo;

    public function __construct(?ProfitLineRepository $repo = null)
    {
        $this->repo = $repo ?: new ProfitLineRepository();
    }

    /** order_profit 是否已部署对外合作线两列（line_type / external_bind_id；缺列时不做对外线、不写新列，旧逻辑零变化） */
    private function externalColumnsReady(): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $fields = Db::name(ProfitLineRepository::ORDER_PROFIT)->getTableFields();
            if (!is_array($fields)) {
                $ready = false;
            } elseif (array_is_list($fields)) {
                $ready = in_array('line_type', $fields, true) && in_array('external_bind_id', $fields, true);
            } else {
                $ready = array_key_exists('line_type', $fields) && array_key_exists('external_bind_id', $fields);
            }
        } catch (\Throwable $e) {
            $ready = false;
        }
        return $ready;
    }

    private function now(): string
    {
        return ProfitLineRules::now();
    }

    public function testOrderIds(): array
    {
        return array_map('intval', (array)ProfitLineRules::cfg('test_order_ids', [547, 990927]));
    }

    /** 测试单判定：配置订单ID / opts.is_test / 订单标记 / 模拟支付标记 */
    public function isTestOrder(array $order, array $opts = []): bool
    {
        if (!empty($opts['is_test']) || !empty($order['is_test'])) {
            return true;
        }
        $oid = (int)($order['order_id'] ?? 0);
        if ($oid > 0 && in_array($oid, $this->testOrderIds(), true)) {
            return true;
        }
        foreach (['msd_mock', 'is_mock'] as $k) {
            if (!empty($order[$k])) {
                return true;
            }
        }
        return false;
    }

    /** 从 store_order 读取订单；产品名/件数从订单商品表补齐（表缺失时容错） */
    public function loadOrder(int $orderId): array
    {
        $row = Db::name('store_order')->where('order_id', $orderId)->find();
        if (!$row) {
            return [];
        }
        $row['order_id'] = (int)$row['order_id'];
        try {
            $items = Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray();
            $pids = array_values(array_unique(array_map(function ($i) {
                return (int)$i['product_id'];
            }, $items)));
            $names = [];
            if ($pids) {
                $names = Db::name('store_product')->whereIn('product_id', $pids)->column('store_name', 'product_id');
            }
            $itemCount = 0;
            $namesList = [];
            foreach ($items as $it) {
                $itemCount += (int)($it['product_num'] ?? 1);
                $n = (string)($names[(int)$it['product_id']] ?? '');
                if ($n !== '' && !in_array($n, $namesList, true)) {
                    $namesList[] = $n;
                }
            }
            $row['item_count'] = $itemCount > 0 ? $itemCount : count($items);
            $row['product_name'] = $namesList ? ($namesList[0] . (count($namesList) > 1 ? ' 等' . count($namesList) . '种' : '')) : '';
        } catch (\Throwable $e) {
            $row['item_count'] = 1;
            $row['product_name'] = '';
        }
        return $row;
    }

    // ==================================================================
    // 归属
    // ==================================================================

    /** 严格直接归因（new 模式用；不回落 invite_bind/role_binding） */
    public function resolveAttribution(array $order): array
    {
        $explicit = (int)($order['distributor_uid'] ?? 0);
        if ($explicit > 0) {
            return ['uid' => $explicit, 'source' => 'order'];
        }
        if ((int)($order['msd_acq_role'] ?? 0) === 2) {
            $uid = (int)($order['msd_acq_uid'] ?? 0);
            if ($uid > 0) {
                return ['uid' => $uid, 'source' => 'msd_acq'];
            }
        }
        return ['uid' => 0, 'source' => 'none'];
    }

    /** 旧规则归因：直接归因 + invite_bind.staff_uid（旧口径；不读 role_binding 全局兜底） */
    public function resolveLegacyAttribution(array $order): array
    {
        $strict = $this->resolveAttribution($order);
        if ($strict['uid'] > 0) {
            return $strict;
        }
        $buyerUid = (int)($order['uid'] ?? 0);
        if ($buyerUid > 0) {
            try {
                $staffUid = (int)Db::name('meishida_invite_bind')->where('uid', $buyerUid)->value('staff_uid');
                if ($staffUid > 0) {
                    return ['uid' => $staffUid, 'source' => 'invite_bind'];
                }
            } catch (\Throwable $e) {
                // 表缺失忽略
            }
        }
        return ['uid' => 0, 'source' => 'none'];
    }

    // ==================================================================
    // 结算
    // ==================================================================

    /**
     * 按订单ID结算并落快照（幂等）
     * @param array $opts gross_profit/cost_amount/cost_module_amount/is_test/order/force
     */
    public function settleOrder(int $orderId, array $opts = [], ?array $admin = null): array
    {
        if (!ProfitLineRules::cfg('v4_enabled', false) && empty($opts['force'])) {
            return [
                'status' => 'disabled',
                'order_id' => $orderId,
                'message' => '分润 V4.1 未启用（profit.v4_enabled=0），未执行任何计算/写入',
            ];
        }
        $order = $opts['order'] ?? $this->loadOrder($orderId);
        if (!$order) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '订单不存在（order_id=' . $orderId . '）', 404);
        }
        $order['order_id'] = (int)($order['order_id'] ?? $orderId);
        return $this->settle($order, $opts);
    }

    /**
     * 按订单数组结算并落快照（幂等；biz_key='o:订单ID'）
     * @return array{created:bool,skipped:bool,order_id:int,snapshot?:array,existing?:array,source_text?:string,human?:string}
     */
    public function settle(array $order, array $opts = []): array
    {
        if (!ProfitLineRules::cfg('v4_enabled', false) && empty($opts['force'])) {
            return ['status' => 'disabled', 'created' => false, 'skipped' => true, 'message' => '分润 V4.1 未启用'];
        }
        $orderId = (int)($order['order_id'] ?? 0);
        if ($orderId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '缺少 order_id', 400, [], 'order_id');
        }
        $merId = (int)($order['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw ProfitLineException::fail('V4_PARAM_INVALID', '订单缺少 mer_id', 400, [], 'mer_id');
        }
        // 可选灰度白名单（profit.v4_merchant_whitelist；空/缺省=全部走 V4；非空时未命中→out_of_scope 由监听回落 V2/旧链路）
        $whitelist = (array)ProfitLineRules::cfg('merchant_whitelist', []);
        if ($whitelist && !in_array($merId, array_map('intval', $whitelist), true) && empty($opts['force'])) {
            return ['status' => 'out_of_scope', 'created' => false, 'skipped' => true, 'order_id' => $orderId, 'mer_id' => $merId];
        }

        // ---- P0（T2，2026-12-20）：比例版本快照 + 成本口径（运费/打包/退款）+ 尾差归平台 ----
        // 开关 profit.p0_rate_snapshot_enabled=1 且 plan.mode='new' 时由 P0 路径接管本单；
        // 返回 mode_not_p0（旧规则商户）→ 继续下方 V4.1 原逻辑（开关关闭时本段不生效，行为零变化）。
        // 开关打开后 P0 抛错必须显性失败：绝不静默落回 V4.1 口径（否则同一账期出现两种比例口径）。
        try {
            /** @var \app\common\repositories\meishida\ProfitP0OrderSettle $p0 */
            $p0 = app()->make(\app\common\repositories\meishida\ProfitP0OrderSettle::class);
            if ($p0->enabled()) {
                $p0Result = $p0->settle($order, $opts);
                if ((string)($p0Result['status'] ?? '') !== 'mode_not_p0') {
                    return $p0Result;
                }
            }
        } catch (ProfitLineException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \think\facade\Log::warning('msd profit p0 settle fail: order=' . $orderId . ' err=' . $e->getMessage());
            throw $e;
        }
        $bizKey = 'o:' . $orderId;
        // 幂等：已有快照直接返回（不可变）
        $exist = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('biz_key', $bizKey)->find();
        if ($exist) {
            return [
                'created' => false,
                'skipped' => true,
                'order_id' => $orderId,
                'existing' => $this->normalizeSnapshot($exist),
                'source_text' => ProfitLineRules::sourceInfo($exist)['text'],
            ];
        }

        $now = $this->now();
        $isTest = $this->isTestOrder($order, $opts);
        $plan = $this->repo->getPlan($merId);
        $mode = $plan['mode'];
        $legacy = $this->repo->legacyRates($merId);

        // ---- 对外合作线判定（老板三步优先级：买家绑定→品牌线；无绑定+外部职人推广+合作生效→对外合作线；否则品牌线）----
        // 规则：开关 msd_profit_ext_enabled / 买家店铺码绑定 / 外部职人合作绑定（审核+启用+有效期+区间复检）。
        // 降级（关开关/无合作/待审/停用/过期/超区间）一律回品牌联盟线并记录 degraded，绝不抛错打断结算。
        $extJudge = null;
        $extJudgeBranch = '';
        $extJudgeReason = '';
        $extJudgeDegraded = [];
        $extPromoterUid = 0;
        $isExternalLine = false;
        $extBindId = 0;
        if ($this->externalColumnsReady()) {
            try {
                /** @var ProfitSplitExternalService $extSvc */
                $extSvc = app()->make(ProfitSplitExternalService::class);
                $promoterOverride = array_key_exists('promoter_uid', $opts) ? $opts['promoter_uid'] : null;
                $extJudge = $extSvc->judgeOrder($orderId, $promoterOverride);
                $extJudgeBranch = (string)($extJudge['branch'] ?? '');
                $extJudgeReason = (string)($extJudge['reason'] ?? '');
                $extJudgeDegraded = (array)($extJudge['degraded'] ?? []);
                $extPromoterUid = (int)($extJudge['promoter_uid'] ?? 0);
                if (empty($extJudge['unavailable']) && (int)($extJudge['line_type'] ?? 1) === ProfitExternalRules::LINE_EXTERNAL) {
                    $isExternalLine = true;
                    $extBindId = (int)($extJudge['external_bind_id'] ?? 0);
                }
            } catch (\Throwable $e) {
                $isExternalLine = false;
                $extBindId = 0;
                $extJudgeBranch = 'external_judge_error';
                $extJudgeReason = '对外合作线判定异常，按品牌联盟线结算：' . $e->getMessage();
                $extJudgeDegraded = ['ext_judge_error'];
                \think\facade\Log::warning('msd profit external judge fail: order=' . $orderId . ' err=' . $e->getMessage());
            }
        }

        // ---- 每单毛利 ----
        $settleAmount = round((float)($order['pay_price'] ?? 0) - (float)($order['pay_postage'] ?? 0), 2);
        if (isset($opts['gross_profit']) && $opts['gross_profit'] !== null && $opts['gross_profit'] !== '') {
            $gross = round((float)$opts['gross_profit'], 2);
            $costAmount = isset($opts['cost_amount']) ? round((float)$opts['cost_amount'], 2) : round($settleAmount - $gross - (float)($opts['cost_module_amount'] ?? 0), 2);
            $costModule = round((float)($opts['cost_module_amount'] ?? 0), 2);
        } else {
            $costAmount = isset($opts['cost_amount']) ? round((float)$opts['cost_amount'], 2) : round((float)($order['cost'] ?? 0), 2);
            $costModule = round((float)($opts['cost_module_amount'] ?? 0), 2);
            $gross = round($settleAmount - $costAmount - $costModule, 2);
        }

        // ---- 归属与比例 ----
        $lineStatus = '';
        $lineId = 0;
        $distUid = 0;
        $distName = '';
        $attrSource = 'none';
        $pending = 0;
        $pendingReason = '';
        $pRate = 0.0;
        $dRate = 0.0;
        $mRate = 0.0;
        $lineRow = null;
        $attr = ['uid' => 0, 'source' => 'none'];
        $snapMode = $mode;

        if ($isExternalLine) {
            // 对外合作线：比例取合作绑定快照（平台 X / 外部职人 Y / 商户 100-X-Y）
            $attr = ['uid' => (int)($extJudge['promoter_uid'] ?? 0), 'source' => 'external_bind'];
            $distUid = (int)$attr['uid'];
            $attrSource = 'external_bind';
            $extRates = (array)($extJudge['rates'] ?? []);
            $pRate = round((float)($extRates['platform'] ?? 0), 2);
            $dRate = round((float)($extRates['staff'] ?? 0), 2);
            $mRate = round((float)($extRates['merchant'] ?? 0), 2);
            $distName = '';
            try {
                $bindRow = (new ProfitExternalRepository())->findBind($merId, $distUid);
                if ($bindRow && !empty($bindRow['staff_name'])) {
                    $distName = (string)$bindRow['staff_name'];
                }
            } catch (\Throwable $e) {
                $distName = '';
            }
            if ($distName === '') {
                $distName = $this->repo->distributorName($distUid);
            }
            $lineStatus = ProfitLineRules::LINE_STATUS_MATCHED;
            $snapMode = 'new';
        } elseif ($mode === 'legacy') {
            $attr = $this->resolveLegacyAttribution($order);
            $distUid = (int)$attr['uid'];
            $attrSource = (string)$attr['source'];
            $pRate = round((float)$legacy['platform_rate'], 2);
            if ($distUid > 0) {
                $dRate = round((float)ProfitLineRules::legacyForDistributor($legacy, $distUid)['distributor_rate'], 2);
                $distName = $this->repo->distributorName($distUid);
                $lineStatus = ProfitLineRules::LINE_STATUS_LEGACY_SALESMAN;
            } else {
                $dRate = 0.0;
                $lineStatus = ProfitLineRules::LINE_STATUS_LEGACY_NATURAL;
            }
            $mRate = round(100 - $pRate - $dRate, 2);
        } else {
            $attr = $this->resolveAttribution($order);
            $distUid = (int)$attr['uid'];
            $attrSource = (string)$attr['source'];
            $base = round((float)$plan['base_platform_rate'], 2);
            if ($distUid <= 0) {
                $pRate = $base;
                $dRate = 0.0;
                $mRate = round(100 - $pRate, 2);
                $lineStatus = ProfitLineRules::LINE_STATUS_NATURAL;
            } else {
                $distName = $this->repo->distributorName($distUid);
                $lines = [];
                foreach ($this->repo->getActiveLines($merId) as $l) {
                    $lines[$l['distributor_uid']] = $l;
                }
                if (isset($lines[$distUid])) {
                    $lineRow = $lines[$distUid];
                    $lineId = (int)$lineRow['line_id'];
                    $pRate = round((float)$lineRow['platform_rate'], 2);
                    $dRate = round((float)$lineRow['distributor_rate'], 2);
                    $mRate = round(100 - $pRate - $dRate, 2);
                    $distName = (string)$lineRow['distributor_name'];
                    $lineStatus = ProfitLineRules::LINE_STATUS_MATCHED;
                } else {
                    // 有职人但无匹配线 → 自然单 + 待核对（不扣职人佣、不错扣）
                    $pRate = $base;
                    $dRate = 0.0;
                    $mRate = round(100 - $pRate, 2);
                    $pending = 1;
                    if ($this->repo->isStoreDistributor($merId, $distUid)) {
                        $lineStatus = ProfitLineRules::LINE_STATUS_LINE_MISSING;
                        $pendingReason = 'line_missing';
                    } else {
                        $lineStatus = ProfitLineRules::LINE_STATUS_NOT_BOUND;
                        $pendingReason = 'distributor_not_bound';
                    }
                }
            }
        }

        // ---- 金额（分位；G<0 保护）----
        if ($gross < 0) {
            $fees = ['platform_fee' => 0.0, 'distributor_fee' => 0.0, 'merchant_gross' => $gross, 'platform_cents' => 0, 'distributor_cents' => 0, 'merchant_cents' => ProfitLineRules::toCents($gross)];
            $pending = 1;
            if ($pendingReason === '') {
                $pendingReason = 'negative_profit';
            }
        } elseif ($isExternalLine) {
            // 对外合作线：整数分分账（平台/职人 floor，尾差归商户，严格闭合）
            $split = ProfitExternalRules::splitCents(ProfitLineRules::toCents($gross), $pRate, $mRate, $dRate);
            $fees = [
                'platform_fee'      => ProfitLineRules::fromCents($split['platform_cents']),
                'distributor_fee'   => ProfitLineRules::fromCents($split['staff_cents']),
                'merchant_gross'    => ProfitLineRules::fromCents($split['merchant_cents']),
                'platform_cents'    => (int)$split['platform_cents'],
                'distributor_cents' => (int)$split['staff_cents'],
                'merchant_cents'    => (int)$split['merchant_cents'],
                'closed'            => !empty($split['closed']),
            ];
        } else {
            $fees = ProfitLineRules::calcFees($gross, $pRate, $dRate);
        }
        $pFee = $fees['platform_fee'];
        $dFee = $fees['distributor_fee'];
        $mGross = $fees['merchant_gross'];

        if ($isExternalLine) {
            // 对外合作线：来源文案 / 一句话公式 / 分账明细（列表结构，职人收益可被角色收益入账识别）
            $sourceInfo = ['type' => 'external', 'text' => '对外合作线·' . ($distName !== '' ? $distName : '外部职人') . ' ' . ProfitLineRules::rateText($dRate) . '%'];
            $human = '对外合作线：每单毛利 ' . ProfitLineRules::moneyText($gross) . '；平台 ' . ProfitLineRules::rateText($pRate) . '% = '
                . ProfitLineRules::moneyText($pFee) . '；外部职人 ' . ProfitLineRules::rateText($dRate) . '% = '
                . ProfitLineRules::moneyText($dFee) . '；商户 ' . ProfitLineRules::rateText($mRate) . '% = ' . ProfitLineRules::moneyText($mGross)
                . '（尾差归商户）';
            $mg100 = ProfitExternalRules::splitCents(10000, $pRate, $mRate, $dRate);
            $mg100Fees = [
                'platform_fee'    => ProfitLineRules::fromCents($mg100['platform_cents']),
                'distributor_fee' => ProfitLineRules::fromCents($mg100['staff_cents']),
                'merchant_gross'  => ProfitLineRules::fromCents($mg100['merchant_cents']),
            ];
            $distribute = [
                [
                    'role_key'  => 'platform',
                    'role_name' => '平台',
                    'rate'      => $pRate,
                    'amount'    => $pFee,
                    'cents'     => ProfitLineRules::toCents($pFee),
                ],
                [
                    'role_key'  => 'external_distributor',
                    'role_name' => $distName !== '' ? $distName : '外部职人',
                    'rate'      => $dRate,
                    'amount'    => $dFee,
                    'cents'     => ProfitLineRules::toCents($dFee),
                    'uid'       => $distUid,
                    'staff_uid' => $distUid,
                    'bind_id'   => $extBindId,
                    'source'    => 'external',
                ],
            ];
        } else {
            // 旧规则快照不应因 G<0 改变 line_status；pending 仍标记
            $sourceInfo = ProfitLineRules::sourceInfo([
                'rule_mode' => $mode === 'new' ? 'new' : 'legacy',
                'line_status' => $lineStatus,
                'distributor_name' => $distName,
                'distributor_rate' => $dRate,
                'distributor_fee' => $dFee,
            ]);
            $human = ProfitLineRules::settleHuman($sourceInfo['text'], $gross, $pRate, $pFee, $dRate, $dFee, $mGross);

            $mg100 = ProfitLineRules::calcFees(100, $pRate, $dRate);
            $distribute = [
                'calc_version' => 'v4',
                'rule_mode' => $mode,
                'line' => $lineRow ? [
                    'line_id' => (int)$lineRow['line_id'],
                    'distributor_uid' => (int)$lineRow['distributor_uid'],
                    'distributor_name' => (string)$lineRow['distributor_name'],
                    'platform_rate' => $pRate,
                    'distributor_rate' => $dRate,
                    'merchant_rate' => $mRate,
                ] : null,
                'natural' => ['platform_rate' => round((float)($mode === 'new' ? $plan['base_platform_rate'] : $legacy['natural']['platform_rate']), 2), 'distributor_rate' => 0.0, 'merchant_rate' => round(100 - (float)($mode === 'new' ? $plan['base_platform_rate'] : $legacy['natural']['platform_rate']), 2)],
                'legacy' => [
                    'platform_rate' => $legacy['platform_rate'],
                    'distributor_rate' => $legacy['distributor_rate'],
                    'merchant_rate' => $legacy['merchant_rate'],
                    'natural' => $legacy['natural'],
                    'rule_name' => $legacy['rule_name'],
                    'rule_id' => $legacy['rule_id'],
                ],
                'platform' => ['rate' => $pRate, 'fee' => $pFee],
                'distributor' => ['uid' => $distUid, 'name' => $distName, 'rate' => $dRate, 'fee' => $dFee, 'source' => $sourceInfo['type'], 'source_text' => $sourceInfo['text'], 'attr_source' => $attrSource],
                'merchant' => ['rate' => $mRate, 'gross' => $mGross],
                'pending_verify' => ['flag' => $pending, 'reason' => $pendingReason],
                'gross_per_100' => ['platform_fee' => $mg100['platform_fee'], 'distributor_fee' => $mg100['distributor_fee'], 'merchant_gross' => $mg100['merchant_gross']],
                'human' => [$human],
            ];
        }
        $changeId = 0;
        if ($mode === 'new') {
            $changeId = (int)($lineRow['effective_change_id'] ?? 0);
            if ($changeId <= 0) {
                $changeId = (int)($plan['effective_change_id'] ?? 0);
            }
        }
        $ruleSnapshot = [
            'calc_version' => 'v4',
            'profit_v4_enabled' => true,
            'mode' => $snapMode,
            'base_platform_rate' => $mode === 'new' ? round((float)$plan['base_platform_rate'], 2) : null,
            'plan' => ['mode' => $mode, 'base_platform_rate' => $plan['base_platform_rate'], 'effective_change_id' => $plan['effective_change_id']],
            'line' => $lineRow ? [
                'line_id' => (int)$lineRow['line_id'],
                'effective_change_id' => $changeId,
                'distributor_uid' => (int)$lineRow['distributor_uid'],
                'distributor_name' => (string)$lineRow['distributor_name'],
                'platform_rate' => $pRate,
                'distributor_rate' => $dRate,
                'merchant_rate' => $mRate,
            ] : null,
            'legacy' => $legacy,
            'attribution' => ['uid' => $distUid, 'source' => $attrSource, 'line_status' => $lineStatus],
            'pending_verify' => ['flag' => $pending, 'reason' => $pendingReason],
            'gross' => ['settle_amount' => $settleAmount, 'cost_amount' => $costAmount, 'cost_module_amount' => $costModule, 'gross_profit' => $gross],
            'is_test' => $isTest,
            'test_order_ids' => $this->testOrderIds(),
            'settled_at' => $now,
        ];
        if ($isExternalLine) {
            $ruleSnapshot['line_type'] = ProfitExternalRules::LINE_EXTERNAL;
            $ruleSnapshot['external'] = [
                'bind_id'        => $extBindId,
                'staff_uid'      => $distUid,
                'staff_name'     => $distName,
                'platform_rate'  => $pRate,
                'staff_rate'     => $dRate,
                'merchant_rate'  => $mRate,
                'branch'         => $extJudgeBranch,
                'reason'         => $extJudgeReason,
                'degraded'       => $extJudgeDegraded,
                'judge'          => (array)($extJudge['snapshot'] ?? []),
                'split_cents'    => [
                    'platform' => ProfitLineRules::toCents($pFee),
                    'staff'    => ProfitLineRules::toCents($dFee),
                    'merchant' => ProfitLineRules::toCents($mGross),
                    'closed'   => ProfitLineRules::toCents($pFee) + ProfitLineRules::toCents($dFee) + ProfitLineRules::toCents($mGross) === ProfitLineRules::toCents($gross),
                ],
            ];
        } elseif ($extJudge !== null && ($extPromoterUid > 0 || !empty($extJudgeDegraded))) {
            // 品牌联盟线（含对外合作降级：关开关/无合作/待审/停用/过期/超区间）→ 标记 degraded 供核对，不静默
            $ruleSnapshot['line_type'] = ProfitExternalRules::LINE_BRAND;
            $ruleSnapshot['external_judge'] = [
                'line_type'    => ProfitExternalRules::LINE_BRAND,
                'promoter_uid' => $extPromoterUid,
                'branch'       => $extJudgeBranch,
                'reason'       => $extJudgeReason,
                'degraded'     => $extJudgeDegraded,
                'hard_degraded'=> (array)($extJudge['hard_degraded'] ?? []),
            ];
        }
        $hash = md5(json_encode([
            'order_id' => $orderId, 'mer_id' => $merId, 'mode' => $snapMode, 'line_id' => $lineId,
            'line_status' => $lineStatus, 'distributor_uid' => $distUid,
            'p' => $pRate, 'd' => $dRate, 'm' => $mRate,
            'pf' => $pFee, 'df' => $dFee, 'mg' => $mGross, 'g' => $gross,
            'pending' => $pending, 'reason' => $pendingReason, 'is_test' => $isTest ? 1 : 0,
        ], JSON_UNESCAPED_UNICODE));

        $row = [
            'order_id' => $orderId,
            'group_order_id' => (int)($order['group_order_id'] ?? 0),
            'mer_id' => $merId,
            'buyer_uid' => (int)($order['uid'] ?? 0),
            'staff_uid' => 0,
            'settle_amount' => $settleAmount,
            'cost_amount' => $costAmount,
            'cost_module_amount' => $costModule,
            'profit_amount' => $gross,
            'distribute_json' => $this->repo->encodeJson($distribute),
            'rule_snapshot_json' => $this->repo->encodeJson($ruleSnapshot),
            'calc_version' => 'v4',
            'snapshot_hash' => $hash,
            'lines_json' => '',
            'merchant_amount' => $mGross,
            'rule_id' => 0,
            'rule_set_id' => 0,
            'rule_set_version' => 0,
            'status' => 1,
            'biz_key' => $bizKey,
            'rule_mode' => $snapMode,
            'line_id' => $lineId,
            'line_status' => $lineStatus,
            'distributor_uid' => $distUid,
            'distributor_name' => $distName,
            'platform_rate' => $pRate,
            'distributor_rate' => $dRate,
            'merchant_rate' => $mRate,
            'platform_fee' => $pFee,
            'distributor_fee' => $dFee,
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
        if ($this->externalColumnsReady()) {
            $row['line_type'] = $isExternalLine ? ProfitExternalRules::LINE_EXTERNAL : ProfitExternalRules::LINE_BRAND;
            $row['external_bind_id'] = $isExternalLine ? $extBindId : null;
        }
        if ($isExternalLine) {
            // 对外合作单：line_type=2 + split_type=1（成交商户拿 merchant_gross；外部职人拿 distributor_fee）
            $row['split_type'] = 1;
        }

        // 只算不写库（演练/对拍/命令 --order 不带 --apply）
        if (!empty($opts['dry_run'])) {
            return [
                'created' => false,
                'skipped' => false,
                'dry_run' => true,
                'order_id' => $orderId,
                'snapshot' => $this->normalizeSnapshot(array_merge(['id' => 0], $row)),
                'source_text' => $sourceInfo['text'],
                'human' => $human,
                'is_test' => $isTest,
            ];
        }

        try {
            $id = (int)Db::name(ProfitLineRepository::ORDER_PROFIT)->insertGetId($row);
        } catch (\Throwable $e) {
            if (ProfitLineRules::isDuplicateKey($e)) {
                $existRow = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('biz_key', $bizKey)->find();
                if ($existRow) {
                    return [
                        'created' => false,
                        'skipped' => true,
                        'order_id' => $orderId,
                        'existing' => $this->normalizeSnapshot($existRow),
                        'source_text' => ProfitLineRules::sourceInfo($existRow)['text'],
                    ];
                }
            }
            throw $e;
        }
        $inserted = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('id', $id)->find();
        return [
            'created' => true,
            'skipped' => false,
            'order_id' => $orderId,
            'profit_id' => $id,
            'snapshot' => $this->normalizeSnapshot($inserted),
            'source_text' => $sourceInfo['text'],
            'human' => $human,
            'is_test' => $isTest,
        ];
    }

    /** 快照行归一化（供结算返回/账单/职人端复用） */
    public function normalizeSnapshot(array $row): array
    {
        $source = ProfitLineRules::sourceInfo($row);
        return [
            'profit_id' => (int)($row['id'] ?? 0),
            'order_id' => (int)$row['order_id'],
            'group_order_id' => (int)($row['group_order_id'] ?? 0),
            'mer_id' => (int)$row['mer_id'],
            'buyer_uid' => (int)($row['buyer_uid'] ?? 0),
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
            'platform_rate' => ProfitLineRules::rateNum($row['platform_rate'] ?? 0),
            'distributor_rate' => ProfitLineRules::rateNum($row['distributor_rate'] ?? 0),
            'merchant_rate' => ProfitLineRules::rateNum($row['merchant_rate'] ?? 0),
            'platform_fee' => ProfitLineRules::money($row['platform_fee'] ?? 0),
            'distributor_fee' => ProfitLineRules::money($row['distributor_fee'] ?? 0),
            'merchant_gross' => ProfitLineRules::money($row['merchant_gross'] ?? 0),
            'distributor_attr_source' => (string)($row['distributor_attr_source'] ?? ''),
            'pending_verify' => (int)($row['pending_verify'] ?? 0),
            'pending_verify_reason' => (string)($row['pending_verify_reason'] ?? ''),
            'pending_verify_reason_text' => ProfitLineRules::PENDING_REASON_TEXT[$row['pending_verify_reason'] ?? ''] ?? '',
            'pending_verify_handled' => (int)($row['pending_verify_handled'] ?? 0),
            'pending_verify_handled_by' => (int)($row['pending_verify_handled_by'] ?? 0),
            'pending_verify_handled_at' => $row['pending_verify_handled_at'] ?? null,
            'pending_verify_action' => (string)($row['pending_verify_action'] ?? ''),
            'pending_verify_remark' => (string)($row['pending_verify_remark'] ?? ''),
            'is_test' => (int)($row['is_test'] ?? 0),
            'line_type' => (int)($row['line_type'] ?? ProfitExternalRules::LINE_BRAND) === ProfitExternalRules::LINE_EXTERNAL
                ? ProfitExternalRules::LINE_EXTERNAL : ProfitExternalRules::LINE_BRAND,
            'line_type_text' => ProfitExternalRules::LINE_TEXT[(int)($row['line_type'] ?? ProfitExternalRules::LINE_BRAND) === ProfitExternalRules::LINE_EXTERNAL
                ? ProfitExternalRules::LINE_EXTERNAL : ProfitExternalRules::LINE_BRAND],
            'external_bind_id' => (int)($row['external_bind_id'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
            'calc_version' => (string)($row['calc_version'] ?? ''),
            'snapshot_hash' => (string)($row['snapshot_hash'] ?? ''),
            'line_source_type' => $source['type'],
            'line_source_text' => $source['text'],
            'create_time' => $row['create_time'] ?? null,
            'update_time' => $row['update_time'] ?? null,
        ];
    }

    /** 查看订单快照详情 */
    public function detail(int $orderId): array
    {
        $row = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('order_id', $orderId)->find();
        if (!$row) {
            throw ProfitLineException::fail('V4_NOT_FOUND', '暂无该订单分润快照', 404);
        }
        $snap = $this->normalizeSnapshot($row);
        $snap['distribute_json'] = $this->repo->decodeJson($row['distribute_json'] ?? '');
        $snap['rule_snapshot_json'] = $this->repo->decodeJson($row['rule_snapshot_json'] ?? '');
        return $snap;
    }

    /**
     * 组单支付成功：逐子单结算（对接 OrderProfitSettleListener；与 V2 settleGroupOrder 同形）
     * @return array{group_order_id:int,orders:array,errors:array}
     */
    public function settleGroupOrder(int $groupId): array
    {
        $ids = [];
        try {
            $ids = Db::name('store_order')->where('group_order_id', $groupId)->where('paid', 1)->column('order_id');
        } catch (\Throwable $e) {
            $ids = [];
        }
        $orders = [];
        $errors = [];
        $outOfScope = [];
        foreach ($ids as $oid) {
            $oid = (int)$oid;
            try {
                $r = $this->settleOrder($oid);
                if (($r['status'] ?? '') === 'out_of_scope') {
                    $outOfScope[] = $oid;
                } else {
                    $orders[$oid] = $r;
                }
            } catch (\Throwable $e) {
                $errors[] = ['order_id' => $oid, 'error' => $e->getMessage()];
            }
        }
        return ['group_order_id' => $groupId, 'orders' => $orders, 'errors' => $errors, 'out_of_scope_order_ids' => $outOfScope];
    }

    /** 状态摘要（命令 --status） */
    public function status(): array
    {
        $out = [
            'enabled' => (bool)ProfitLineRules::cfg('v4_enabled', false),
            'switch_key' => 'profit.v4_enabled',
            'calc_version' => 'v4',
            'test_order_ids' => $this->testOrderIds(),
            'plans' => ['legacy' => 0, 'new' => 0],
            'snapshots' => ['total' => 0, 'v4' => 0, 'legacy' => 0, 'new' => 0, 'pending_verify' => 0, 'is_test' => 0],
        ];
        try {
            $out['plans']['new'] = Db::name(ProfitLineRepository::PLAN)->where('mode', 'new')->count();
            $out['plans']['legacy'] = Db::name('merchant')->where('is_del', 0)->count() - $out['plans']['new'];
            $out['snapshots']['total'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->count();
            $out['snapshots']['v4'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('calc_version', 'v4')->count();
            $out['snapshots']['legacy'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('rule_mode', 'legacy')->count();
            $out['snapshots']['new'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('rule_mode', 'new')->count();
            $out['snapshots']['pending_verify'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('pending_verify', 1)->where('pending_verify_handled', 0)->where('is_test', 0)->count();
            $out['snapshots']['is_test'] = Db::name(ProfitLineRepository::ORDER_PROFIT)->where('is_test', 1)->count();
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
        }
        return $out;
    }
}
