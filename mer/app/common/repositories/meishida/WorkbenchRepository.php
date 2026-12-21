<?php
// +----------------------------------------------------------------------
// | 每食达 V3 Phase1 · B1 工作台只读聚合（Workbench BFF）
// | 文件：app/common/repositories/meishida/WorkbenchRepository.php
// | 路由：GET /sys/meishida/workbench/summary（节点 meishida/workbench/summary = 12391）
// |       GET /sys/meishida/workbench/lst    （节点 meishida/workbench/lst    = 12392）
// |
// | 口径（D7 已拍板：必须区分「今日待办」与「存量体检」，全部实时 SQL/PHP 聚合、不写库）：
// |   待办（groups[].count，计入 kpi.pending_total）：
// |     product_pending     store_product.is_del=0 + ext.audit_status IN (1,2)（待审+驳回待改）
// |     join                beta_apply.is_del=0 + status IN (0,3,4)
// |     after_sale          after_sale.is_del=0 + (status=1 OR (status=2 AND refund_status IN (-1,0)))
// |     logistics_exception msd_logistics_exception.status IN (0,1,2)（未结案：待处理/处理中/已解决待关闭）
// |     zero_pay            meishida_zero_pay.status=0（待确认）
// |     withdraw            meishida_withdraw.status=0（待审核）
// |     rfq                 meishida_rfq.is_del=0 + status IN (1,2,3)
// |     pay_alert           meishida_pay_alert.status IN (0,1)（待处理/待人工补单）
// |   产品风险筛选（groups[].count = 待处理；stock_count / stock.* = 存量体检）：
// |     no_cost            待处理=audit_status IN (1,2) 且 cost<=0/NULL；存量=已通过(cost<=0)（D7「在售缺成本」口径）
// |     compliance         待处理=audit_status IN (1,2) 且缺合规必填(5项)/进口单证；存量=全量缺合规
// |     negative_profit    待处理=audit_status IN (1,2) 且负毛利；存量=全量负毛利
// |       - 合规口径复用 ProductPublishGuardService::missingComplianceGroups（与审核/列表同源）；
// |       - 负毛利口径镜像 ProductPublishGuardService::negativeProfitIssues（可见 SKU 对外批发价或
// |         启用的 restaurant 档位价 < 成本；SKU 无成本时回退商品 cost；无 SKU 时按商品级兜底）。
// |   禁用行：
// |     profit_v2           分润 V2 未启用（msd_profit_v2_enabled=0）时仅展示 open 告警，不计入待办、不引导操作。
// |   存量体检 stock.*（固定 3 项）：
// |     no_cost.count         已通过（在售/已下架）缺成本；breakdown: in_sale/off_shelf/pending/draft/no_ext/total
// |     compliance.count       全量缺合规；breakdown: approved/pending/draft/no_ext/total
// |     negative_profit.count  全量负毛利；breakdown: approved/pending/draft/no_ext/total
// |
// | 降级：单组/单类 try/catch，失败 group.count=null,error=true 并进 degraded_types，不整体 500；
// |       产品风险分析失败只影响 no_cost/compliance/negative_profit 三组（及对应 stock）。
// | 安全：只读 SELECT；不新增表/不写库/不缓存；返回不含手机号/token 等完整 PII（买家仅昵称/ID）。
// | 权限：控制器按当前管理员实时 checkAuth 生成 access/caps；本仓储只做展示层降级，不做鉴权。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\ProductPublishGuardService;
use think\facade\Db;
use think\facade\Log;

class WorkbenchRepository
{
    // ---------- 分组 key（固定顺序；与前端/B1 契约一致） ----------
    const TYPE_PRODUCT_PENDING = 'product_pending';
    const TYPE_NEGATIVE_PROFIT = 'negative_profit';
    const TYPE_NO_COST = 'no_cost';
    const TYPE_COMPLIANCE = 'compliance';
    const TYPE_JOIN = 'join';
    const TYPE_AFTER_SALE = 'after_sale';
    const TYPE_LOGISTICS_EXCEPTION = 'logistics_exception';
    const TYPE_ZERO_PAY = 'zero_pay';
    const TYPE_WITHDRAW = 'withdraw';
    const TYPE_RFQ = 'rfq';
    const TYPE_PAY_ALERT = 'pay_alert';
    const TYPE_PROFIT_V2 = 'profit_v2';
    const TYPE_ALL = 'all';

    /** 全部 12 个分组（固定展示顺序） */
    const GROUPS = [
        self::TYPE_PRODUCT_PENDING,
        self::TYPE_NEGATIVE_PROFIT,
        self::TYPE_NO_COST,
        self::TYPE_COMPLIANCE,
        self::TYPE_JOIN,
        self::TYPE_AFTER_SALE,
        self::TYPE_LOGISTICS_EXCEPTION,
        self::TYPE_ZERO_PAY,
        self::TYPE_WITHDRAW,
        self::TYPE_RFQ,
        self::TYPE_PAY_ALERT,
        self::TYPE_PROFIT_V2,
    ];

    /** 计入 pending_total 的 8 个主待办组 */
    const PRIMARY_TYPES = [
        self::TYPE_PRODUCT_PENDING,
        self::TYPE_JOIN,
        self::TYPE_AFTER_SALE,
        self::TYPE_LOGISTICS_EXCEPTION,
        self::TYPE_ZERO_PAY,
        self::TYPE_WITHDRAW,
        self::TYPE_RFQ,
        self::TYPE_PAY_ALERT,
    ];

    /** 产品风险筛选组（待处理 + 存量体检） */
    const RISK_TYPES = [
        self::TYPE_NEGATIVE_PROFIT,
        self::TYPE_NO_COST,
        self::TYPE_COMPLIANCE,
    ];

    const LABELS = [
        self::TYPE_PRODUCT_PENDING => '待审商品',
        self::TYPE_NEGATIVE_PROFIT => '负毛利',
        self::TYPE_NO_COST => '缺成本',
        self::TYPE_COMPLIANCE => '合规待补',
        self::TYPE_JOIN => '入驻审核',
        self::TYPE_AFTER_SALE => '售后/退款',
        self::TYPE_LOGISTICS_EXCEPTION => '履约异常',
        self::TYPE_ZERO_PAY => '0元待确认',
        self::TYPE_WITHDRAW => '提现待审核',
        self::TYPE_RFQ => '求购待处理',
        self::TYPE_PAY_ALERT => '支付告警',
        self::TYPE_PROFIT_V2 => '分润异常（V2 未启用）',
    ];

    const SEVERITY = [
        self::TYPE_PRODUCT_PENDING => 'high',
        self::TYPE_NEGATIVE_PROFIT => 'high',
        self::TYPE_NO_COST => 'low',
        self::TYPE_COMPLIANCE => 'medium',
        self::TYPE_JOIN => 'high',
        self::TYPE_AFTER_SALE => 'high',
        self::TYPE_LOGISTICS_EXCEPTION => 'high',
        self::TYPE_ZERO_PAY => 'medium',
        self::TYPE_WITHDRAW => 'medium',
        self::TYPE_RFQ => 'medium',
        self::TYPE_PAY_ALERT => 'high',
        self::TYPE_PROFIT_V2 => 'info',
    ];

    const KIND = [
        self::TYPE_PRODUCT_PENDING => 'pending',
        self::TYPE_NEGATIVE_PROFIT => 'product_risk',
        self::TYPE_NO_COST => 'product_risk',
        self::TYPE_COMPLIANCE => 'product_risk',
        self::TYPE_JOIN => 'pending',
        self::TYPE_AFTER_SALE => 'pending',
        self::TYPE_LOGISTICS_EXCEPTION => 'pending',
        self::TYPE_ZERO_PAY => 'pending',
        self::TYPE_WITHDRAW => 'pending',
        self::TYPE_RFQ => 'pending',
        self::TYPE_PAY_ALERT => 'pending',
        self::TYPE_PROFIT_V2 => 'disabled',
    ];

    /** 目标页（url 带 /admin 前缀，与 /sys/meishida/todo/summary 既有约定一致；route 为前端路由相对路径） */
    const URL = [
        self::TYPE_PRODUCT_PENDING => '/admin/meishida/product-center/pending',
        self::TYPE_NEGATIVE_PROFIT => '/admin/meishida/product-center?filter=negative&status=pending',
        self::TYPE_NO_COST => '/admin/meishida/product-center?filter=cost&status=pending',
        self::TYPE_COMPLIANCE => '/admin/meishida/product-center?filter=compliance&status=pending',
        self::TYPE_JOIN => '/admin/meishida/beta-apply?status=0',
        self::TYPE_AFTER_SALE => '/admin/meishida/after-sale?status=1',
        self::TYPE_LOGISTICS_EXCEPTION => '/admin/meishida/logistics-exception',
        self::TYPE_ZERO_PAY => '/admin/meishida/zero-pay',
        self::TYPE_WITHDRAW => '/admin/meishida/settlement?tab=withdraw&status=0',
        self::TYPE_RFQ => '/admin/meishida/market-manage?tab=rfq',
        self::TYPE_PAY_ALERT => '/admin/meishida/pay-monitor',
        self::TYPE_PROFIT_V2 => '',
    ];

    const ROUTE = [
        self::TYPE_PRODUCT_PENDING => '/meishida/product-center/pending',
        self::TYPE_NEGATIVE_PROFIT => '/meishida/product-center?filter=negative&status=pending',
        self::TYPE_NO_COST => '/meishida/product-center?filter=cost&status=pending',
        self::TYPE_COMPLIANCE => '/meishida/product-center?filter=compliance&status=pending',
        self::TYPE_JOIN => '/meishida/beta-apply?status=0',
        self::TYPE_AFTER_SALE => '/meishida/after-sale?status=1',
        self::TYPE_LOGISTICS_EXCEPTION => '/meishida/logistics-exception',
        self::TYPE_ZERO_PAY => '/meishida/zero-pay',
        self::TYPE_WITHDRAW => '/meishida/settlement?tab=withdraw&status=0',
        self::TYPE_RFQ => '/meishida/market-manage?tab=rfq',
        self::TYPE_PAY_ALERT => '/meishida/pay-monitor',
        self::TYPE_PROFIT_V2 => '',
    ];

    const ACTION = [
        self::TYPE_PRODUCT_PENDING => '去审核',
        self::TYPE_NEGATIVE_PROFIT => '去审核',
        self::TYPE_NO_COST => '去查看',
        self::TYPE_COMPLIANCE => '去查看',
        self::TYPE_JOIN => '去审核',
        self::TYPE_AFTER_SALE => '去处理',
        self::TYPE_LOGISTICS_EXCEPTION => '去处理',
        self::TYPE_ZERO_PAY => '去确认',
        self::TYPE_WITHDRAW => '去审核',
        self::TYPE_RFQ => '去处理',
        self::TYPE_PAY_ALERT => '去处理',
        self::TYPE_PROFIT_V2 => '',
    ];

    const HINTS = [
        self::TYPE_PRODUCT_PENDING => '待审 + 驳回待改（两张列表合计）；待审按预检拆分为可过 / 不可过 / 需确认（可过才可批量通过）；「去审核」进入待审队列',
        self::TYPE_NEGATIVE_PROFIT => '按审核口径：可见规格的对外批发价或启用档位价低于成本；待处理只算待审/驳回，已通过存量与草稿另计（见存量体检）',
        self::TYPE_NO_COST => '成本价未填或 ≤0；待处理只算待审/驳回；已通过存量（在售/已下架）与草稿另计（见存量体检）',
        self::TYPE_COMPLIANCE => '合规必填 3 项（净含量/保质期/贮存条件）及进口单证；产地/生产商为建议填写（不阻断）；待处理只算待审/驳回，已通过存量与草稿另计（见存量体检）',
        self::TYPE_JOIN => '待审核 / 待补件 / 待复审（已驳回待重提）',
        self::TYPE_AFTER_SALE => '待审核 / 退款失败待重试 / 待人工退款',
        self::TYPE_LOGISTICS_EXCEPTION => '未结案异常：待处理 / 处理中 / 已解决待关闭',
        self::TYPE_ZERO_PAY => '券后 0 元 / 拿样 / 金币兑换等 0 元单待平台确认',
        self::TYPE_WITHDRAW => '提现待审核；待打款不纳入本期',
        self::TYPE_RFQ => '待审核 / 新求购 / 待撮合 / 待选报价',
        self::TYPE_PAY_ALERT => '支付回调失败/对账差异：待处理 + 待人工补单',
        self::TYPE_PROFIT_V2 => '分润 V2 未启用；仅展示未处理告警，不纳入待办、不引导操作',
    ];

    /** 类型别名（lst?type=） */
    const TYPE_ALIASES = [
        '' => self::TYPE_ALL,
        'all' => self::TYPE_ALL,
        'product_pending' => self::TYPE_PRODUCT_PENDING,
        'pending_product' => self::TYPE_PRODUCT_PENDING,
        'product' => self::TYPE_PRODUCT_PENDING,
        'negative_profit' => self::TYPE_NEGATIVE_PROFIT,
        'negative' => self::TYPE_NEGATIVE_PROFIT,
        'no_cost' => self::TYPE_NO_COST,
        'cost' => self::TYPE_NO_COST,
        'compliance' => self::TYPE_COMPLIANCE,
        'join' => self::TYPE_JOIN,
        'beta_apply' => self::TYPE_JOIN,
        'after_sale' => self::TYPE_AFTER_SALE,
        'after-sale' => self::TYPE_AFTER_SALE,
        'logistics_exception' => self::TYPE_LOGISTICS_EXCEPTION,
        'logistics' => self::TYPE_LOGISTICS_EXCEPTION,
        'zero_pay' => self::TYPE_ZERO_PAY,
        'zero-pay' => self::TYPE_ZERO_PAY,
        'withdraw' => self::TYPE_WITHDRAW,
        'rfq' => self::TYPE_RFQ,
        'pay_alert' => self::TYPE_PAY_ALERT,
        'pay-alert' => self::TYPE_PAY_ALERT,
        'profit_v2' => self::TYPE_PROFIT_V2,
        'profit' => self::TYPE_PROFIT_V2,
    ];

    const DEFAULT_LIMIT = 10;
    const MAX_LIMIT = 100;
    const SUMMARY_TOP_ITEMS = 3;
    const ALL_LIST_CAP_PER_TYPE = 500;

    const JOIN_STATUS_TEXT = [0 => '待审核', 3 => '待补件', 4 => '待复审'];
    const AFTER_SALE_TYPE_TEXT = [1 => '货损', 2 => '少件', 3 => '其他'];
    const RFQ_STATUS_TEXT = [1 => '待审核', 2 => '待撮合', 3 => '待选报价'];
    const WITHDRAW_SOURCE_TEXT = ['profit' => '分润收益', 'reward' => '推广奖励'];
    const PAY_ALERT_STATUS_TEXT = [0 => '待处理', 1 => '待人工补单'];
    const LOGISTICS_STATUS_TEXT = [0 => '待处理', 1 => '处理中', 2 => '已解决'];
    const ZERO_PAY_STATUS_TEXT = [0 => '待确认'];

    /**
     * 支付告警业务文案（工作台面向运营；不直接展示 v3_query_error / fake_paid 等内部码）。
     * 口径与 MeishidaPayAlertRepository::TYPE_TEXT / REASON_TEXT 对应，但按工作台可读性改写。
     */
    const PAY_BIZ_TEXT = [
        'order' => '订单',
        'refund' => '退款',
        'recharge' => '充值',
        'group' => '团购',
    ];
    const PAY_ALERT_TYPE_TEXT = [
        'notify_verify_fail' => '支付回调验签/解密失败',
        'notify_handle_fail' => '支付回调处理异常',
        'notify_apply_fail' => '支付回调成功但本地未入账',
        'autocancel_query_fail' => '超时取消前支付状态查询失败',
        'autocancel_replay_fail' => '支付已成功但补单失败',
        'autocancel_paid_cancelled' => '支付已成功但订单已取消',
        'autocancel_cancel_race' => '取消后检测到支付',
        'notify_refund_fail' => '退款通知处理失败',
        'notify_refund_apply_fail' => '退款通知成功但本地未入账',
        'recon_diff' => '对账差异（资金级）',
    ];
    const PAY_ALERT_REASON_TEXT = [
        'v3_query_error' => '支付状态查询异常',
        'b2b_query_error' => '支付状态查询异常',
        'fake_paid' => '疑似假支付（本地已支付、微信无记录）',
        'missing_local' => '微信有、本地无（漏单）',
        'notify_lost' => '微信已支付、本地未入账（回调丢失）',
        'amount_mismatch' => '金额不一致',
        'time_skew' => '支付时间差异',
        'replay_failed' => '补单后仍未入账',
        'paid_after_cancel' => '订单已取消但微信已支付',
        'apply_fail' => '本地状态未置已支付',
        'order_missing' => '本地订单不存在',
        'refund_amount_mismatch' => '退款金额与本地不一致',
        'refund_order_missing' => '本地退款单不存在',
        'msg_signature_fail' => '消息签名校验失败',
        'token_missing' => '消息推送配置缺失',
        'json_invalid' => '消息体格式异常',
    ];
    /** 分润异常类型业务文案（不直接展示 negative_profit 等内部码） */
    const PROFIT_ALERT_TYPE_TEXT = [
        'negative_profit' => '订单负利润',
        'profit_alert' => '分润异常',
        'commission' => '佣金异常',
    ];

    // ======================================================================
    // 对外：类型归一
    // ======================================================================

    /**
     * 归一列表类型；非法返回 null（控制器返回业务 400）。
     */
    public function normalizeType(string $type): ?string
    {
        $key = strtolower(trim($type));
        if ($key === '') $key = 'all';
        return self::TYPE_ALIASES[$key] ?? null;
    }

    // ======================================================================
    // 对外：汇总
    // ======================================================================

    /**
     * 工作台汇总（12 组 + 存量体检 + KPI + 权限 caps）。
     *
     * @param array $access [groupKey => ['can_access'=>bool,'access_note'=>string]]（控制器实时判权）
     * @param array $caps   当前账号动作能力（控制器实时判权）
     * @return array
     */
    public function summary(array $access = [], array $caps = []): array
    {
        $gen = date('Y-m-d H:i:s');
        $v2Enabled = $this->readV2Enabled();

        // 产品风险一次性分析（失败只影响 3 个风险组 + stock）
        $risk = null;
        $riskErr = false;
        try {
            $risk = $this->analyzeProductRisk();
        } catch (\Throwable $e) {
            $riskErr = true;
            $this->logError('product_risk', $e);
        }

        $groups = [];
        $degraded = [];
        $gc = [];
        $stockCounts = [];
        $pendingPrecheck = null;

        foreach (self::GROUPS as $key) {
            $err = false;
            $count = null;
            $stockCount = null;
            $breakdown = [];
            $items = [];
            // 目标页默认值；join / product_pending / 风险组按"首个非零状态"动态覆盖（P1 修复）
            $gUrl = self::URL[$key];
            $gRoute = self::ROUTE[$key];
            $gAction = self::ACTION[$key];

            try {
                if ($key === self::TYPE_PRODUCT_PENDING) {
                    $r = $this->fetchProductPending(self::SUMMARY_TOP_ITEMS, 0);
                    $count = (int)$r['count'];
                    $breakdown = $r['breakdown'];
                    $items = $r['items'];
                    $pendingPrecheck = $r['precheck'] ?? null;
                    $gUrl = (string)$r['url'];
                    $gRoute = (string)$r['route'];
                    $gAction = (string)$r['action_text'];
                } elseif (in_array($key, self::RISK_TYPES, true)) {
                    if ($riskErr || $risk === null) {
                        throw new \RuntimeException('product risk analysis unavailable');
                    }
                    $c = $risk['counts'][$key];
                    $count = (int)$c['pending'];
                    $pendingItems = $risk['items'][$key] ?? [];
                    $items = array_slice($pendingItems, 0, self::SUMMARY_TOP_ITEMS);
                    // P0-3：分层落页（数字=可点条数）：
                    //   待处理(待审/驳回) → 商品中心 异常筛选+待审；存量(已通过在售+下架) → 异常筛选+已通过
                    $filterKey = $key === self::TYPE_NO_COST ? 'cost' : ($key === self::TYPE_COMPLIANCE ? 'compliance' : 'negative');
                    $pendingQ = 'filter=' . $filterKey . '&status=pending';
                    $rejectedQ = 'filter=' . $filterKey . '&status=rejected';
                    $approvedQ = 'filter=' . $filterKey . '&status=approved';
                    $draftQ = 'filter=' . $filterKey . '&status=draft';
                    if ($count > 0) {
                        $gUrl = '/admin/meishida/product-center?' . $pendingQ;
                        $gRoute = '/meishida/product-center?' . $pendingQ;
                        $gAction = '去处理';
                    } else {
                        $gUrl = '/admin/meishida/product-center?' . $approvedQ;
                        $gRoute = '/meishida/product-center?' . $approvedQ;
                        $gAction = '去查看';
                    }
                    // P0-3：缺成本/缺合规/负毛利存量 = 已通过（在售 + 已下架）；待审/草稿另计（与存量体检卡同数）
                    $stockCount = (int)$c['approved'];
                    $breakdown = [
                        ['key' => 'pending', 'label' => '待审', 'count' => (int)($c['pending_audit'] ?? 0), 'url' => '/admin/meishida/product-center?' . $pendingQ, 'route' => '/meishida/product-center?' . $pendingQ],
                        ['key' => 'rejected', 'label' => '驳回待改', 'count' => (int)($c['pending_rejected'] ?? 0), 'url' => '/admin/meishida/product-center?' . $rejectedQ, 'route' => '/meishida/product-center?' . $rejectedQ],
                        ['key' => 'approved', 'label' => '已通过存量', 'count' => (int)$c['approved'], 'url' => '/admin/meishida/product-center?' . $approvedQ, 'route' => '/meishida/product-center?' . $approvedQ],
                        ['key' => 'draft', 'label' => '草稿', 'count' => (int)$c['draft'], 'url' => '/admin/meishida/product-center?' . $draftQ, 'route' => '/meishida/product-center?' . $draftQ],
                        ['key' => 'no_ext', 'label' => '无扩展资料', 'count' => (int)$c['no_ext'], 'url' => '/admin/meishida/product-center?' . $draftQ, 'route' => '/meishida/product-center?' . $draftQ],
                    ];
                } elseif ($key === self::TYPE_PROFIT_V2) {
                    $r = $this->fetchProfitV2(self::SUMMARY_TOP_ITEMS, 0);
                    $count = (int)$r['count'];
                    $breakdown = $r['breakdown'];
                    $items = $r['items'];
                } else {
                    $r = $this->fetchSimple($key, self::SUMMARY_TOP_ITEMS, 0);
                    $count = (int)$r['count'];
                    $breakdown = $r['breakdown'];
                    $items = $r['items'];
                    if (!empty($r['url'])) {
                        $gUrl = (string)$r['url'];
                        $gRoute = (string)$r['route'];
                        $gAction = (string)$r['action_text'];
                    }
                }
            } catch (\Throwable $e) {
                $err = true;
                $degraded[] = $key;
                $count = null;
                $stockCount = null;
                $breakdown = [];
                $items = [];
                $gUrl = self::URL[$key];
                $gRoute = self::ROUTE[$key];
                $gAction = self::ACTION[$key];
                $this->logError($key, $e);
            }

            $a = $access[$key] ?? [];
            $canAccess = !empty($a['can_access']);
            $accessNote = (string)($a['access_note'] ?? '');
            $isDisabled = $key === self::TYPE_PROFIT_V2;
            if ($isDisabled) {
                // 禁用行：始终用干净文案覆盖控制器传入的 access_note（旧文案含内部开关/open 字样，可能不经 UI 展示但会进接口）
                $canAccess = false;
                $accessNote = '分润 V2 未启用；仅展示未处理告警，不提供操作入口';
            }

            $groups[] = [
                'key' => $key,
                'label' => self::LABELS[$key],
                'count' => $err ? null : $count,
                'stock_count' => ($err || $isDisabled) ? null : $stockCount,
                'severity' => self::SEVERITY[$key],
                'kind' => self::KIND[$key],
                'items' => $err ? [] : $this->presentItems($items),
                'url' => $gUrl,
                'route' => $gRoute,
                'action_text' => $gAction,
                'can_access' => $canAccess,
                'access_note' => $accessNote,
                'hint' => self::HINTS[$key],
                'error' => $err,
                'breakdown' => $breakdown,
            ];
            $gc[$key] = $err ? null : $count;
            if ($key === self::TYPE_NO_COST || $key === self::TYPE_COMPLIANCE || $key === self::TYPE_NEGATIVE_PROFIT) {
                $stockCounts[$key] = $err ? null : $stockCount;
            }
        }

        // 存量体检（固定 3 项；单类失败各自 error/count=null）
        $stock = $this->buildStock($risk, $riskErr, $access, $gen);

        // KPI
        $pendingTotal = 0;
        $pendingOk = true;
        foreach (self::PRIMARY_TYPES as $t) {
            if ($gc[$t] === null) {
                $pendingOk = false;
                break;
            }
            $pendingTotal += (int)$gc[$t];
        }
        $riskPending = 0;
        $riskPendingOk = true;
        foreach (self::RISK_TYPES as $t) {
            if ($gc[$t] === null) {
                $riskPendingOk = false;
                break;
            }
            $riskPending += (int)$gc[$t];
        }
        $stockTotal = 0;
        $stockOk = true;
        foreach (self::RISK_TYPES as $t) {
            if (!isset($stockCounts[$t]) || $stockCounts[$t] === null) {
                $stockOk = false;
                break;
            }
            $stockTotal += (int)$stockCounts[$t];
        }

        return [
            'generated_at' => $gen,
            'v2_enabled' => $v2Enabled,
            'kpi' => [
                'pending_total' => $pendingOk ? $pendingTotal : null,
                'product_pending' => $gc[self::TYPE_PRODUCT_PENDING],
                // P0-3：待审队列拆分（可过 / 不可过 / 需确认；与队列页同一预检口径）
                'product_pending_approvable' => $pendingPrecheck['approvable'] ?? null,
                'product_pending_blocked' => $pendingPrecheck['blocked'] ?? null,
                'product_pending_confirm' => $pendingPrecheck['confirm'] ?? null,
                'join_pending' => $gc[self::TYPE_JOIN],
                'after_sale' => $gc[self::TYPE_AFTER_SALE],
                'logistics_exception' => $gc[self::TYPE_LOGISTICS_EXCEPTION],
                'zero_pay' => $gc[self::TYPE_ZERO_PAY],
                'withdraw' => $gc[self::TYPE_WITHDRAW],
                'rfq' => $gc[self::TYPE_RFQ],
                'pay_alert' => $gc[self::TYPE_PAY_ALERT],
                'product_risk_pending' => $riskPendingOk ? $riskPending : null,
                'stock_total' => $stockOk ? $stockTotal : null,
                'stock_no_cost' => $stockCounts[self::TYPE_NO_COST] ?? null,
                'stock_compliance' => $stockCounts[self::TYPE_COMPLIANCE] ?? null,
                'stock_negative_profit' => $stockCounts[self::TYPE_NEGATIVE_PROFIT] ?? null,
                // P0-3：质量未评分 / 质量低（只算已评分；按已通过存量口径，待审/草稿在明细 breakdown 另计）
                'stock_quality_unscored' => $risk['quality']['unscored']['approved'] ?? null,
                'stock_quality_low' => $risk['quality']['low']['approved'] ?? null,
            ],
            'stock' => $stock,
            'groups' => $groups,
            'degraded' => count($degraded) > 0,
            'degraded_types' => $degraded,
            'caps' => $caps,
        ];
    }

    // ======================================================================
    // 对外：列表
    // ======================================================================

    /**
     * 工作台任务列表。
     * type=all 时归并 8 个主待办组（按等待最久优先）；产品风险组与 profit_v2 作单类 tab。
     *
     * @param string $type 已归一或原始类型
     * @param int    $page 1 起
     * @param int    $limit 1..100
     * @param array  $access 同 summary()
     * @param array  $caps
     * @return array
     */
    public function lst(string $type, int $page, int $limit, array $access = [], array $caps = []): array
    {
        $norm = $this->normalizeType($type);
        if ($norm === null) $norm = self::TYPE_ALL;
        $page = max(1, $page);
        $limit = max(1, min(self::MAX_LIMIT, $limit > 0 ? $limit : self::DEFAULT_LIMIT));
        $gen = date('Y-m-d H:i:s');

        if ($norm === self::TYPE_ALL) {
            return $this->lstAll($page, $limit, $access, $gen);
        }

        $a = $access[$norm] ?? [];
        $canAccess = !empty($a['can_access']);
        $accessNote = (string)($a['access_note'] ?? '');
        if ($norm === self::TYPE_PROFIT_V2) {
            $canAccess = false;
            $accessNote = '分润 V2 未启用；仅展示未处理告警，不提供操作入口';
        }
        $label = self::LABELS[$norm];
        $base = [
            'type' => $norm,
            'label' => $label,
            'total' => null,
            'page' => $page,
            'limit' => $limit,
            'list' => [],
            'error' => false,
            'degraded' => false,
            'degraded_types' => [],
            'can_access' => $canAccess,
            'access_note' => $accessNote,
            'generated_at' => $gen,
        ];

        try {
            if (in_array($norm, self::RISK_TYPES, true)) {
                $risk = $this->analyzeProductRisk();
                $all = $risk['items'][$norm] ?? [];
                $total = (int)($risk['counts'][$norm]['pending'] ?? 0);
                $slice = array_slice($all, ($page - 1) * $limit, $limit);
                $base['total'] = $total;
                $base['list'] = $this->presentItems($slice);
            } elseif ($norm === self::TYPE_PROFIT_V2) {
                $r = $this->fetchProfitV2($limit, ($page - 1) * $limit);
                $base['total'] = (int)$r['count'];
                $base['list'] = $this->presentItems($r['items']);
            } else {
                $r = $this->fetchSimple($norm, $limit, ($page - 1) * $limit);
                $base['total'] = (int)$r['count'];
                $base['list'] = $this->presentItems($r['items']);
            }
        } catch (\Throwable $e) {
            $this->logError($norm, $e);
            // P2 修复：单类失败 total=null（与 summary 语义一致），由 error/degraded 标明；不伪造 0
            $base['total'] = null;
            $base['error'] = true;
            $base['degraded'] = true;
            $base['degraded_types'] = [$norm];
        }
        return $base;
    }

    /**
     * 全部待办：8 个主待办组归并；等待最久优先；分页。
     */
    private function lstAll(int $page, int $limit, array $access, string $gen): array
    {
        $take = min(self::ALL_LIST_CAP_PER_TYPE, $page * $limit);
        $merged = [];
        $degraded = [];
        $total = 0;
        $anyAccess = false;
        foreach (self::PRIMARY_TYPES as $t) {
            $a = $access[$t] ?? [];
            if (!empty($a['can_access'])) $anyAccess = true;
            try {
                $r = $this->fetchSimple($t, $take, 0);
                $total += (int)$r['count'];
                $merged = array_merge($merged, $r['items']);
            } catch (\Throwable $e) {
                $degraded[] = $t;
                $this->logError($t, $e);
            }
        }
        $order = array_flip(self::PRIMARY_TYPES);
        usort($merged, function ($a, $b) use ($order) {
            $ta = (int)($a['_wait_ts'] ?? 0);
            $tb = (int)($b['_wait_ts'] ?? 0);
            $ta = $ta > 0 ? $ta : PHP_INT_MAX;
            $tb = $tb > 0 ? $tb : PHP_INT_MAX;
            if ($ta !== $tb) return $ta <=> $tb;
            $oa = $order[$a['type'] ?? ''] ?? 99;
            $ob = $order[$b['type'] ?? ''] ?? 99;
            if ($oa !== $ob) return $oa <=> $ob;
            return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
        });
        $list = array_slice($merged, ($page - 1) * $limit, $limit);
        return [
            'type' => self::TYPE_ALL,
            'label' => '全部待办',
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'list' => $this->presentItems($list),
            'error' => false,
            'degraded' => count($degraded) > 0,
            'degraded_types' => $degraded,
            'can_access' => $anyAccess,
            'access_note' => $anyAccess ? '' : '当前账号无可处理的待办页权限，请先在「设置 → 权限管理 → 角色权限」勾选对应菜单',
            'generated_at' => $gen,
        ];
    }

    // ======================================================================
    // 分组取数（8 个主待办 + profit_v2）
    // ======================================================================

    private function fetchSimple(string $type, int $limit, int $offset): array
    {
        switch ($type) {
            case self::TYPE_PRODUCT_PENDING:
                return $this->fetchProductPending($limit, $offset);
            case self::TYPE_JOIN:
                return $this->fetchJoin($limit, $offset);
            case self::TYPE_AFTER_SALE:
                return $this->fetchAfterSale($limit, $offset);
            case self::TYPE_LOGISTICS_EXCEPTION:
                return $this->fetchLogisticsException($limit, $offset);
            case self::TYPE_ZERO_PAY:
                return $this->fetchZeroPay($limit, $offset);
            case self::TYPE_WITHDRAW:
                return $this->fetchWithdraw($limit, $offset);
            case self::TYPE_RFQ:
                return $this->fetchRfq($limit, $offset);
            case self::TYPE_PAY_ALERT:
                return $this->fetchPayAlert($limit, $offset);
        }
        throw new \RuntimeException('unsupported workbench type: ' . $type);
    }

    /** 待审商品：ext.audit_status IN (1,2)（待审 + 驳回待改） */
    private function fetchProductPending(int $limit, int $offset): array
    {
        $base = Db::name('meishida_product_ext')->alias('e')
            ->join('store_product p', 'p.product_id = e.product_id')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->where('p.is_del', 0)
            ->whereIn('e.audit_status', [1, 2]);

        $rows = (clone $base)->field('e.audit_status AS st, COUNT(*) AS c')->group('e.audit_status')->select()->toArray();
        $map = [1 => 0, 2 => 0];
        foreach ($rows as $r) {
            $s = (int)$r['st'];
            if (isset($map[$s])) $map[$s] = (int)$r['c'];
        }
        $count = $map[1] + $map[2];
        // P0-3：待审队列可过/不可过/需确认拆分（与审核队列同一预检口径；只读）
        $approvable = 0;
        $blocked = 0;
        $confirm = 0;
        try {
            $checkRows = (clone $base)->where('e.audit_status', 1)
                ->field('p.product_id,p.price,p.cost,p.image,p.is_price_negotiable,e.audit_status')
                ->select()->toArray();
            foreach ($checkRows as $cr) {
                $ck = \app\common\services\meishida\ProductAuditPrecheckService::check((int)$cr['product_id'], [
                    'price' => (float)($cr['price'] ?? 0),
                    'cost' => (float)($cr['cost'] ?? 0),
                    'image' => (string)($cr['image'] ?? ''),
                    'is_price_negotiable' => (int)($cr['is_price_negotiable'] ?? 0),
                ], ['audit_status' => 1]);
                if ($ck['approve_state'] === 'blocked') {
                    $blocked++;
                } elseif ($ck['approve_state'] === 'confirm') {
                    $confirm++;
                } else {
                    $approvable++;
                }
            }
        } catch (\Throwable $e) {
            // 预检失败不阻断待办计数；可过/不可过置 null（页面显示 —，不伪造 0）
            $approvable = null;
            $blocked = null;
            $confirm = null;
            $this->logError('product_pending_precheck', $e);
        }
        $breakdown = [
            ['key' => 'pending', 'label' => '待审', 'count' => $map[1], 'url' => '/admin/meishida/product-center/pending', 'route' => '/meishida/product-center/pending'],
            ['key' => 'rejected', 'label' => '驳回待改', 'count' => $map[2], 'url' => '/admin/meishida/product-center/rejected', 'route' => '/meishida/product-center/rejected'],
            ['key' => 'approvable', 'label' => '可过', 'count' => $approvable, 'url' => '/admin/meishida/product-center/pending?filter=approvable', 'route' => '/meishida/product-center/pending?filter=approvable'],
            ['key' => 'blocked', 'label' => '不可过', 'count' => $blocked, 'url' => '/admin/meishida/product-center/pending?filter=blocked', 'route' => '/meishida/product-center/pending?filter=blocked'],
            ['key' => 'confirm', 'label' => '需确认', 'count' => $confirm, 'url' => '/admin/meishida/product-center/pending?filter=confirm', 'route' => '/meishida/product-center/pending?filter=confirm'],
        ];

        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('p.product_id,p.store_name,p.price,p.stock,p.mer_id,m.mer_name,e.audit_status,e.reject_reason,e.submit_time,e.update_time')
                ->orderRaw('COALESCE(e.submit_time, e.update_time) ASC, p.product_id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $pid = (int)$r['product_id'];
                $st = (int)$r['audit_status'];
                $name = trim((string)($r['store_name'] ?? ''));
                $merName = trim((string)($r['mer_name'] ?? ''));
                $price = number_format((float)($r['price'] ?? 0), 2, '.', '');
                $time = (string)($r['submit_time'] ?: ($r['update_time'] ?: ''));
                $isPending = $st === 1;
                $sub = ['商品 #' . $pid];
                if ($merName !== '') $sub[] = '商户 ' . $merName;
                $sub[] = '售价 ¥' . $price;
                $sub[] = '库存 ' . (int)($r['stock'] ?? 0);
                $reason = trim((string)($r['reject_reason'] ?? ''));
                if (!$isPending && $reason !== '') $sub[] = '驳回原因：' . mb_substr($reason, 0, 40);
                $items[] = $this->makeItem([
                    'id' => $pid,
                    'type' => self::TYPE_PRODUCT_PENDING,
                    'title' => $name !== '' ? $name : ('商品 #' . $pid),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => $isPending ? '待审' : '驳回待改',
                    'time' => $time,
                    'url' => $isPending ? '/admin/meishida/product-center/pending?id=' . $pid : '/admin/meishida/product-center/rejected',
                    'route' => $isPending ? '/meishida/product-center/pending?id=' . $pid : '/meishida/product-center/rejected',
                ]);
            }
        }
        // P1 修复：URL/动作按"首个非零状态"动态落页（待审非空→status=1；仅驳回→status=2），
        // 保证 count 与落页可见行数一致（count=audit_status 1+2；breakdown 分开列示）。
        if ($map[1] > 0) {
            $target = 1;
            $action = '去审核';
        } elseif ($map[2] > 0) {
            $target = 2;
            $action = '去查看处理';
        } else {
            $target = 1;
            $action = '去审核';
        }
        return [
            'count' => $count,
            'precheck' => ['approvable' => $approvable, 'blocked' => $blocked, 'confirm' => $confirm, 'total' => $map[1]],
            'breakdown' => $breakdown,
            'items' => $items,
            'url' => $target === 1 ? '/admin/meishida/product-center/pending' : '/admin/meishida/product-center/rejected',
            'route' => $target === 1 ? '/meishida/product-center/pending' : '/meishida/product-center/rejected',
            'action_text' => $action,
        ];
    }

    /** 入驻审核：beta_apply is_del=0 status IN (0,3,4) */
    private function fetchJoin(int $limit, int $offset): array
    {
        $base = Db::name('meishida_beta_apply')
            ->where('is_del', 0)
            ->whereIn('status', [0, 3, 4]);
        // P0-3：测试入驻申请（测试766 / 测电话测试）不进待办、不计入入驻数
        $testJoinIds = \app\common\services\meishida\TestDataIsolationService::testJoinIds();
        if ($testJoinIds) {
            $base->whereNotIn('id', $testJoinIds);
        }

        $rows = (clone $base)->field('status,COUNT(*) AS c')->group('status')->select()->toArray();
        $map = [0 => 0, 3 => 0, 4 => 0];
        foreach ($rows as $r) {
            $s = (int)$r['status'];
            if (isset($map[$s])) $map[$s] = (int)$r['c'];
        }
        $breakdown = [
            ['key' => 'pending', 'label' => '待审核', 'count' => $map[0], 'url' => '/admin/meishida/beta-apply?status=0', 'route' => '/meishida/beta-apply?status=0'],
            ['key' => 'returned', 'label' => '待补件', 'count' => $map[3], 'url' => '/admin/meishida/beta-apply?status=3', 'route' => '/meishida/beta-apply?status=3'],
            ['key' => 'rejected', 'label' => '待复审', 'count' => $map[4], 'url' => '/admin/meishida/beta-apply?status=4', 'route' => '/meishida/beta-apply?status=4'],
        ];

        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('id,mer_name,contact_name,city,status,quality_grade,return_reason,reject_reason,submit_time,create_time,resubmit_count')
                ->orderRaw('COALESCE(submit_time, create_time) ASC, id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['id'];
                $st = (int)$r['status'];
                $name = trim((string)($r['mer_name'] ?? ''));
                $time = (string)($r['submit_time'] ?: ($r['create_time'] ?: ''));
                $sub = ['申请 #' . $id];
                if (!empty($r['city'])) $sub[] = (string)$r['city'];
                if (!empty($r['contact_name'])) $sub[] = '联系人 ' . (string)$r['contact_name'];
                if (!empty($r['quality_grade'])) $sub[] = '资质 ' . (string)$r['quality_grade'] . ' 级';
                if ($st === 4 && (int)($r['resubmit_count'] ?? 0) > 0) $sub[] = '已重提 ' . (int)$r['resubmit_count'] . ' 次';
                $url = '/admin/meishida/beta-apply?status=' . $st;
                $route = '/meishida/beta-apply?status=' . $st;
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_JOIN,
                    'title' => $name !== '' ? $name : ('入驻申请 #' . $id),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => self::JOIN_STATUS_TEXT[$st] ?? '待处理',
                    'time' => $time,
                    'url' => $url,
                    'route' => $route,
                ]);
            }
        }
        // P1 修复：join count=待审核(0)+待补件(3)+待复审(4)，URL 按首个非零状态动态落页（0→3→4）；
        // 当前 0=0/3=2/4=1 → 落 ?status=3（待补件 2 行），不再落到 0 行的待审核 tab。
        if ($map[0] > 0) {
            $target = 0;
            $action = '去审核';
        } elseif ($map[3] > 0) {
            $target = 3;
            $action = '去跟进';
        } elseif ($map[4] > 0) {
            $target = 4;
            $action = '去复审';
        } else {
            $target = 0;
            $action = '去审核';
        }
        return [
            'count' => $map[0] + $map[3] + $map[4],
            'breakdown' => $breakdown,
            'items' => $items,
            'url' => '/admin/meishida/beta-apply?status=' . $target,
            'route' => '/meishida/beta-apply?status=' . $target,
            'action_text' => $action,
        ];
    }

    /** 售后/退款：待审核 + 退款失败待重试 + 待人工退款 */
    private function fetchAfterSale(int $limit, int $offset): array
    {
        $base = Db::name('meishida_after_sale')->alias('a')
            ->leftJoin('store_order o', 'o.order_id = a.order_id')
            ->leftJoin('merchant m', 'm.mer_id = a.mer_id')
            ->where('a.is_del', 0)
            ->whereRaw('(a.status = 1 OR (a.status = 2 AND COALESCE(a.refund_status, 0) IN (-1, 0)))');

        $rows = (clone $base)->field('a.status,a.refund_status,COUNT(*) AS c')->group('a.status,a.refund_status')->select()->toArray();
        $wait = 0;
        $fail = 0;
        $none = 0;
        foreach ($rows as $r) {
            $st = (int)$r['status'];
            $rs = $r['refund_status'] === null ? 0 : (int)$r['refund_status'];
            $c = (int)$r['c'];
            if ($st === 1) $wait += $c;
            elseif ($st === 2 && $rs === -1) $fail += $c;
            elseif ($st === 2) $none += $c;
        }
        $breakdown = [
            ['key' => 'wait', 'label' => '待审核', 'count' => $wait, 'url' => '/admin/meishida/after-sale?status=1', 'route' => '/meishida/after-sale?status=1'],
            ['key' => 'refund_fail', 'label' => '退款失败待重试', 'count' => $fail, 'url' => '/admin/meishida/after-sale?only_fail=1', 'route' => '/meishida/after-sale?only_fail=1'],
            ['key' => 'refund_none', 'label' => '待人工退款', 'count' => $none, 'url' => '/admin/meishida/after-sale?status=2&refund_status=0', 'route' => '/meishida/after-sale?status=2&refund_status=0'],
        ];

        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('a.id,a.order_id,o.order_sn,a.mer_id,m.mer_name,a.type,a.qty,a.amount,a.status,a.refund_status,a.refund_fail_reason,a.create_time,a.audit_time')
                ->orderRaw('COALESCE(a.create_time, a.audit_time) ASC, a.id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['id'];
                $st = (int)$r['status'];
                $rs = $r['refund_status'] === null ? 0 : (int)$r['refund_status'];
                $orderSn = (string)($r['order_sn'] ?? '');
                $merName = trim((string)($r['mer_name'] ?? ''));
                $typeText = self::AFTER_SALE_TYPE_TEXT[(int)($r['type'] ?? 0)] ?? '其他';
                $amount = number_format((float)($r['amount'] ?? 0), 2, '.', '');
                $time = $this->fmtTime($r['create_time'] ?: $r['audit_time']);
                if ($st === 1) {
                    $statusText = '待审核'; $url = '/admin/meishida/after-sale?status=1'; $route = '/meishida/after-sale?status=1';
                } elseif ($rs === -1) {
                    $statusText = '退款失败待重试'; $url = '/admin/meishida/after-sale?only_fail=1'; $route = '/meishida/after-sale?only_fail=1';
                } else {
                    $statusText = '待人工退款'; $url = '/admin/meishida/after-sale?status=2&refund_status=0'; $route = '/meishida/after-sale?status=2&refund_status=0';
                }
                $sub = ['售后单 #' . $id];
                if ($orderSn !== '') $sub[] = '订单 ' . $orderSn;
                if ($merName !== '') $sub[] = '商户 ' . $merName;
                $sub[] = $typeText . ' × ' . (int)($r['qty'] ?? 0);
                $sub[] = '申请 ¥' . $amount;
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_AFTER_SALE,
                    'title' => '售后单 #' . $id . ($orderSn !== '' ? ' · 订单 ' . $orderSn : ''),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => $statusText,
                    'time' => $time,
                    'url' => $url,
                    'route' => $route,
                ]);
            }
        }
        return ['count' => $wait + $fail + $none, 'breakdown' => $breakdown, 'items' => $items];
    }

    /** 履约异常：msd_logistics_exception status IN (0,1,2)（未结案） */
    private function fetchLogisticsException(int $limit, int $offset): array
    {
        $base = Db::name('msd_logistics_exception')->whereIn('status', [0, 1, 2]);
        $rows = (clone $base)->field('status,COUNT(*) AS c')->group('status')->select()->toArray();
        $map = [0 => 0, 1 => 0, 2 => 0];
        foreach ($rows as $r) {
            $s = (int)$r['status'];
            if (isset($map[$s])) $map[$s] = (int)$r['c'];
        }
        $breakdown = [
            ['key' => 'pending', 'label' => '待处理', 'count' => $map[0], 'url' => '/admin/meishida/logistics-exception?status=0', 'route' => '/meishida/logistics-exception?status=0'],
            ['key' => 'processing', 'label' => '处理中', 'count' => $map[1], 'url' => '/admin/meishida/logistics-exception?status=1', 'route' => '/meishida/logistics-exception?status=1'],
            ['key' => 'resolved', 'label' => '已解决待关闭', 'count' => $map[2], 'url' => '/admin/meishida/logistics-exception?status=2', 'route' => '/meishida/logistics-exception?status=2'],
        ];
        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('exception_id,exception_no,order_sn,type,type_text,severity,status,description,reported_at,create_time,response_due')
                ->orderRaw('COALESCE(reported_at, create_time) ASC, exception_id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['exception_id'];
                $exNo = (string)($r['exception_no'] ?? '');
                $orderSn = (string)($r['order_sn'] ?? '');
                $st = (int)$r['status'];
                $typeText = (string)($r['type_text'] ?: ($r['type'] ?? '其他'));
                $time = $this->fmtTime($r['reported_at'] ?: $r['create_time']);
                $sub = [];
                if ($orderSn !== '') $sub[] = '订单 ' . $orderSn;
                $sub[] = '类型 ' . $typeText;
                $sub[] = '严重度 ' . (int)($r['severity'] ?? 1);
                $desc = trim((string)($r['description'] ?? ''));
                if ($desc !== '') $sub[] = mb_substr($desc, 0, 40);
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_LOGISTICS_EXCEPTION,
                    'title' => '异常 ' . ($exNo !== '' ? $exNo : ('#' . $id)) . ($orderSn !== '' ? ' · 订单 ' . $orderSn : ''),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => self::LOGISTICS_STATUS_TEXT[$st] ?? '未知',
                    'time' => $time,
                    'url' => '/admin/meishida/logistics-exception',
                    'route' => '/meishida/logistics-exception',
                ]);
            }
        }
        return ['count' => $map[0] + $map[1] + $map[2], 'breakdown' => $breakdown, 'items' => $items];
    }

    /** 0 元待确认：meishida_zero_pay status=0 */
    private function fetchZeroPay(int $limit, int $offset): array
    {
        $base = Db::name('meishida_zero_pay')->where('status', 0);
        $count = (int)(clone $base)->count();
        $breakdown = [
            ['key' => 'pending', 'label' => '待确认', 'count' => $count, 'url' => '/admin/meishida/zero-pay', 'route' => '/meishida/zero-pay'],
        ];
        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('id,group_order_sn,pay_price,status,create_time')
                ->orderRaw('COALESCE(create_time, update_time) ASC, id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['id'];
                $sn = (string)($r['group_order_sn'] ?? '');
                $pay = number_format((float)($r['pay_price'] ?? 0), 2, '.', '');
                $sub = [];
                if ($sn !== '') $sub[] = '组单 ' . $sn;
                $sub[] = '实付 ¥' . $pay;
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_ZERO_PAY,
                    'title' => '0元确认单 #' . $id,
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => self::ZERO_PAY_STATUS_TEXT[0],
                    'time' => $this->fmtTime($r['create_time']),
                    'url' => '/admin/meishida/zero-pay',
                    'route' => '/meishida/zero-pay',
                ]);
            }
        }
        return ['count' => $count, 'breakdown' => $breakdown, 'items' => $items];
    }

    /** 提现待审核：meishida_withdraw status=0 */
    private function fetchWithdraw(int $limit, int $offset): array
    {
        $base = Db::name('meishida_withdraw')->alias('a')->where('a.status', 0);
        $count = (int)(clone $base)->count();
        $breakdown = [
            ['key' => 'pending', 'label' => '待审核', 'count' => $count, 'url' => '/admin/meishida/settlement?tab=withdraw&status=0', 'route' => '/meishida/settlement?tab=withdraw&status=0'],
        ];
        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->leftJoin('user u', 'u.uid = a.uid')
                ->field('a.withdraw_id,a.withdraw_sn,a.uid,u.nickname,a.amount,a.fee,a.net_amount,a.source,a.account_type,a.create_time')
                ->orderRaw('a.create_time ASC, a.withdraw_id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['withdraw_id'];
                $sn = (string)($r['withdraw_sn'] ?? '');
                $source = (string)($r['source'] ?? '');
                $sourceText = self::WITHDRAW_SOURCE_TEXT[$source] ?? ($source !== '' ? $source : '—');
                $amount = number_format((float)($r['amount'] ?? 0), 2, '.', '');
                $net = number_format((float)($r['net_amount'] ?? 0), 2, '.', '');
                $nickname = trim((string)($r['nickname'] ?? ''));
                $sub = ['用户 #' . (int)($r['uid'] ?? 0)];
                if ($nickname !== '') $sub[] = $nickname;
                $sub[] = '来源 ' . $sourceText;
                $sub[] = '申请 ¥' . $amount;
                $sub[] = '到账 ¥' . $net;
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_WITHDRAW,
                    'title' => '提现单 ' . ($sn !== '' ? $sn : ('#' . $id)),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => '待审核',
                    'time' => $this->fmtTime($r['create_time']),
                    'url' => '/admin/meishida/settlement?tab=withdraw&status=0',
                    'route' => '/meishida/settlement?tab=withdraw&status=0',
                ]);
            }
        }
        return ['count' => $count, 'breakdown' => $breakdown, 'items' => $items];
    }

    /** 求购待处理：meishida_rfq is_del=0 status IN (1,2,3) */
    private function fetchRfq(int $limit, int $offset): array
    {
        $base = Db::name('meishida_rfq')->where('is_del', 0)->whereIn('status', [1, 2, 3]);
        $rows = (clone $base)->field('status,quote_count,COUNT(*) AS c')->group('status,quote_count')->select()->toArray();
        $pending = 0;
        $new = 0;
        $matching = 0;
        $choosing = 0;
        foreach ($rows as $r) {
            $st = (int)$r['status'];
            $qc = (int)($r['quote_count'] ?? 0);
            $c = (int)$r['c'];
            if ($st === 1) $pending += $c;
            elseif ($st === 2) {
                if ($qc > 0) $matching += $c; else $new += $c;
            } elseif ($st === 3) $choosing += $c;
        }
        $breakdown = [
            ['key' => 'pending', 'label' => '待审核', 'count' => $pending, 'url' => '/admin/meishida/market-manage?tab=rfq&status=1', 'route' => '/meishida/market-manage?tab=rfq&status=1'],
            ['key' => 'new', 'label' => '新求购', 'count' => $new, 'url' => '/admin/meishida/market-manage?tab=rfq&status=2', 'route' => '/meishida/market-manage?tab=rfq&status=2'],
            ['key' => 'matching', 'label' => '待撮合', 'count' => $matching, 'url' => '/admin/meishida/market-manage?tab=rfq&status=2', 'route' => '/meishida/market-manage?tab=rfq&status=2'],
            ['key' => 'choosing', 'label' => '待选报价', 'count' => $choosing, 'url' => '/admin/meishida/market-manage?tab=rfq&status=3', 'route' => '/meishida/market-manage?tab=rfq&status=3'],
        ];
        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('rfq_id,title,market_path,spec_desc,qty,unit,quote_count,status,deadline,create_time,expect_price_min,expect_price_max')
                ->orderRaw('create_time ASC, rfq_id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['rfq_id'];
                $st = (int)$r['status'];
                $qc = (int)($r['quote_count'] ?? 0);
                $title = trim((string)($r['title'] ?? ''));
                $path = trim((string)($r['market_path'] ?? ''));
                $deadline = (string)($r['deadline'] ?? '');
                if ($st === 1) { $statusText = '待审核'; $bucket = 'pending'; }
                elseif ($st === 2 && $qc > 0) { $statusText = '待撮合'; $bucket = 'matching'; }
                elseif ($st === 2) { $statusText = '新求购'; $bucket = 'new'; }
                else { $statusText = '待选报价'; $bucket = 'choosing'; }
                $sub = [];
                if ($path !== '') $sub[] = $path;
                $sub[] = '数量 ' . (int)($r['qty'] ?? 0) . (string)($r['unit'] ?? '');
                $sub[] = '已报价 ' . $qc . ' 条';
                if ($deadline !== '') $sub[] = '截止 ' . $deadline;
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_RFQ,
                    'title' => $title !== '' ? $title : ('求购 #' . $id),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => $statusText,
                    'time' => $this->fmtTime($r['create_time']),
                    'url' => '/admin/meishida/market-manage?tab=rfq&status=' . $st,
                    'route' => '/meishida/market-manage?tab=rfq&status=' . $st,
                ]);
            }
        }
        return ['count' => $pending + $new + $matching + $choosing, 'breakdown' => $breakdown, 'items' => $items];
    }

    /** 支付告警：meishida_pay_alert status IN (0,1)（待处理 + 待人工补单） */
    private function fetchPayAlert(int $limit, int $offset): array
    {
        $base = Db::name('meishida_pay_alert')->whereIn('status', [0, 1]);
        $rows = (clone $base)->field('status,COUNT(*) AS c')->group('status')->select()->toArray();
        $pending = 0;
        $manual = 0;
        foreach ($rows as $r) {
            $s = (int)$r['status'];
            $c = (int)$r['c'];
            if ($s === 0) $pending += $c;
            elseif ($s === 1) $manual += $c;
        }
        $breakdown = [
            ['key' => 'pending', 'label' => '待处理', 'count' => $pending, 'url' => '/admin/meishida/pay-monitor', 'route' => '/meishida/pay-monitor'],
            ['key' => 'manual', 'label' => '待人工补单', 'count' => $manual, 'url' => '/admin/meishida/pay-monitor', 'route' => '/meishida/pay-monitor'],
        ];
        $items = [];
        if ($limit > 0) {
            $list = (clone $base)
                ->field('alert_id,out_trade_no,biz_type,alert_type,reason,status,fail_count,consec_fail,first_fail_time,last_fail_time,create_time')
                ->orderRaw('COALESCE(first_fail_time, create_time) ASC, alert_id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['alert_id'];
                $sn = (string)($r['out_trade_no'] ?? '');
                $st = (int)$r['status'];
                $bizRaw = (string)($r['biz_type'] ?? '');
                $typeRaw = (string)($r['alert_type'] ?? '');
                $reasonRaw = (string)($r['reason'] ?? '');
                // 业务文案映射（不直接展示 v3_query_error / fake_paid 等内部码；raw 仅放 debug 供排查）
                $bizText = self::PAY_BIZ_TEXT[$bizRaw] ?? '业务单';
                $typeText = self::PAY_ALERT_TYPE_TEXT[$typeRaw] ?? '支付异常';
                $reasonText = self::PAY_ALERT_REASON_TEXT[$reasonRaw] ?? ($reasonRaw !== '' ? '原因待排查' : '');
                $sub = [];
                $sub[] = '业务 ' . $bizText;
                $sub[] = '类型 ' . $typeText;
                if ($reasonText !== '') $sub[] = '原因 ' . $reasonText;
                $sub[] = '失败 ' . (int)($r['fail_count'] ?? 0) . ' 次';
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_PAY_ALERT,
                    'title' => '支付告警 #' . $id . ($sn !== '' ? ' · ' . $sn : ''),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => self::PAY_ALERT_STATUS_TEXT[$st] ?? '待处理',
                    'time' => $this->fmtTime($r['first_fail_time'] ?: ($r['last_fail_time'] ?: $r['create_time'])),
                    'url' => '/admin/meishida/pay-monitor',
                    'route' => '/meishida/pay-monitor',
                    'debug' => [
                        'biz_type_raw' => $bizRaw,
                        'alert_type_raw' => $typeRaw,
                        'reason_raw' => $reasonRaw,
                    ],
                ]);
            }
        }
        return ['count' => $pending + $manual, 'breakdown' => $breakdown, 'items' => $items];
    }

    /** 分润异常（V2 未启用；仅展示 open 告警，不纳入待办） */
    private function fetchProfitV2(int $limit, int $offset): array
    {
        $base = Db::name('meishida_profit_alert');
        $total = (int)(clone $base)->count();
        $open = (int)(clone $base)->where('status', 0)->count();
        $resolved = max(0, $total - $open);
        $breakdown = [
            ['key' => 'open', 'label' => '未处理/待审核', 'count' => $open, 'url' => '', 'route' => ''],
            ['key' => 'resolved', 'label' => '已处理/已定性', 'count' => $resolved, 'url' => '', 'route' => ''],
            ['key' => 'total', 'label' => '历史合计', 'count' => $total, 'url' => '', 'route' => ''],
        ];
        $items = [];
        if ($limit > 0) {
            $list = (clone $base)->where('status', 0)
                ->field('alert_id,type,mer_id,order_id,message,status,create_time')
                ->orderRaw('create_time ASC, alert_id ASC')
                ->limit($offset, $limit)
                ->select()->toArray();
            foreach ($list as $r) {
                $id = (int)$r['alert_id'];
                $msg = trim((string)($r['message'] ?? ''));
                $sub = ['商户 #' . (int)($r['mer_id'] ?? 0), '订单 #' . (int)($r['order_id'] ?? 0)];
                if ($msg !== '') $sub[] = mb_substr($msg, 0, 60);
                $typeRaw = (string)($r['type'] ?? '');
                $items[] = $this->makeItem([
                    'id' => $id,
                    'type' => self::TYPE_PROFIT_V2,
                    'title' => '分润异常 #' . $id . ' · ' . (self::PROFIT_ALERT_TYPE_TEXT[$typeRaw] ?? '分润异常'),
                    'sub_title' => implode(' · ', $sub),
                    'status_text' => '未处理',
                    'time' => $this->fmtTime($r['create_time']),
                    'url' => '',
                    'route' => '',
                ]);
            }
        }
        return ['count' => $open, 'breakdown' => $breakdown, 'items' => $items];
    }

    // ======================================================================
    // 产品风险分析：缺成本 / 缺合规 / 负毛利（口径与 ProductPublishGuardService 对齐）
    // ======================================================================

    /**
     * 一次性读取商品 + 可见 SKU + 启用 restaurant 档位价，计算 3 类风险计数与待处理条目。
     * 只读；商品约 300 件、SKU 约 300、档位约 700，单次扫描即可。
     *
     * @return array{counts:array,items:array}
     * @throws \Throwable
     */
    private function analyzeProductRisk(): array
    {
        $rows = Db::name('store_product')->alias('p')
            ->leftJoin('meishida_product_ext e', 'e.product_id = p.product_id')
            ->leftJoin('merchant m', 'm.mer_id = p.mer_id')
            ->where('p.is_del', 0)
            ->field('p.product_id,p.store_name,p.price,p.cost,p.is_show,p.is_price_negotiable,p.mer_id,p.create_time,m.mer_name,'
                . 'e.product_id AS ext_pid,e.audit_status,e.quality_score,e.net_content,e.shelf_life,e.origin,e.producer,e.storage_temp,'
                . 'e.is_import,e.import_docs,e.submit_time,e.update_time,e.reject_reason')
            ->order('p.product_id', 'asc')
            ->select()->toArray();

        $skuRows = Db::name('store_product_attr_value')
            ->where('is_show', 1)
            ->field('product_id,sku,`unique`,price,cost')
            ->select()->toArray();
        $skuMap = [];
        foreach ($skuRows as $s) {
            $skuMap[(int)$s['product_id']][] = $s;
        }

        $tierRows = Db::name('product_tier_price')
            ->where('status', 1)
            ->where('customer_type', 'restaurant')
            ->field('product_id,attr_unique,min_qty,price')
            ->select()->toArray();
        $tierMap = [];
        foreach ($tierRows as $t) {
            $tierMap[(int)$t['product_id']][(string)($t['attr_unique'] ?? '')][] = $t;
        }

        $counts = [
            self::TYPE_NO_COST => ['pending' => 0, 'pending_audit' => 0, 'pending_rejected' => 0, 'approved' => 0, 'draft' => 0, 'no_ext' => 0, 'in_sale' => 0, 'off_shelf' => 0, 'total' => 0],
            self::TYPE_COMPLIANCE => ['pending' => 0, 'pending_audit' => 0, 'pending_rejected' => 0, 'approved' => 0, 'draft' => 0, 'no_ext' => 0, 'in_sale' => 0, 'off_shelf' => 0, 'total' => 0],
            self::TYPE_NEGATIVE_PROFIT => ['pending' => 0, 'pending_audit' => 0, 'pending_rejected' => 0, 'approved' => 0, 'draft' => 0, 'no_ext' => 0, 'in_sale' => 0, 'off_shelf' => 0, 'total' => 0],
        ];
        // P0-3：质量未评分 / 质量低（只算已评分 <60），按 在售/已下架/待审/草稿/无扩展 分层
        $qBucketKeys = ['in_sale', 'off_shelf', 'pending', 'draft', 'no_ext', 'approved', 'total'];
        $quality = [
            'unscored' => array_fill_keys($qBucketKeys, 0),
            'low' => array_fill_keys($qBucketKeys, 0),
        ];
        $items = [
            self::TYPE_NO_COST => [],
            self::TYPE_COMPLIANCE => [],
            self::TYPE_NEGATIVE_PROFIT => [],
        ];

        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $hasExt = $r['ext_pid'] !== null;
            $audit = $hasExt ? (int)$r['audit_status'] : -1;
            $isPending = ($audit === 1 || $audit === 2);
            $isApproved = ($audit === 3);
            $isNoExt = ($audit === -1);
            $bucket = $isPending ? 'pending' : ($isApproved ? 'approved' : ($isNoExt ? 'no_ext' : 'draft'));
            // P0-3：质量分层桶（已通过再分在售/已下架）
            $qBucket = $isPending
                ? 'pending'
                : ($isApproved ? ((int)$r['is_show'] === 1 ? 'in_sale' : 'off_shelf') : ($isNoExt ? 'no_ext' : 'draft'));
            $qScore = (int)($r['quality_score'] ?? 0);
            $qKey = $qScore <= 0 ? 'unscored' : ($qScore < 60 ? 'low' : '');
            if ($qKey !== '') {
                $quality[$qKey][$qBucket]++;
                $quality[$qKey]['total']++;
                if ($isApproved) {
                    $quality[$qKey]['approved']++;
                }
            }

            $name = trim((string)($r['store_name'] ?? ''));
            $merName = trim((string)($r['mer_name'] ?? ''));
            $time = (string)($r['submit_time'] ?: ($r['update_time'] ?: ($r['create_time'] ?: '')));
            $statusText = $audit === 1 ? '待审' : ($audit === 2 ? '驳回待改' : ($audit === 3 ? '已通过' : ($isNoExt ? '无扩展资料' : '草稿')));
            // P0-3：待审条目直达待审队列并定位商品（新商品中心）；驳回条目进驳回列表
            $itemUrl = $audit === 2 ? '/admin/meishida/product-center/rejected' : '/admin/meishida/product-center/pending?id=' . $pid;
            $itemRoute = $audit === 2 ? '/meishida/product-center/rejected' : '/meishida/product-center/pending?id=' . $pid;
            $baseSub = ['商品 #' . $pid];
            if ($merName !== '') $baseSub[] = '商户 ' . $merName;
            $price = number_format((float)($r['price'] ?? 0), 2, '.', '');
            $baseSub[] = '售价 ¥' . $price;

            // ---- 缺成本（p.cost <= 0 或 NULL）
            $noCost = ($r['cost'] === null || (float)$r['cost'] <= 0);
            if ($noCost) {
                $counts[self::TYPE_NO_COST][$bucket]++;
                $counts[self::TYPE_NO_COST]['total']++;
                if ($isPending) $counts[self::TYPE_NO_COST][$audit === 1 ? 'pending_audit' : 'pending_rejected']++;
                if ($isApproved) {
                    if ((int)$r['is_show'] === 1) $counts[self::TYPE_NO_COST]['in_sale']++;
                    else $counts[self::TYPE_NO_COST]['off_shelf']++;
                }
                if ($isPending) {
                    $items[self::TYPE_NO_COST][] = $this->makeItem([
                        'id' => $pid,
                        'type' => self::TYPE_NO_COST,
                        'title' => $name !== '' ? $name : ('商品 #' . $pid),
                        'sub_title' => implode(' · ', array_merge($baseSub, ['成本未填/≤0'])),
                        'status_text' => $statusText,
                        'time' => $time,
                        'url' => $itemUrl,
                        'route' => $itemRoute,
                    ]);
                }
            }

            // ---- 缺合规（复用发布闸门同源口径：必填 5 项 + 进口单证条件必填）
            $extForGuard = [
                'net_content' => (string)($r['net_content'] ?? ''),
                'shelf_life' => (string)($r['shelf_life'] ?? ''),
                'origin' => (string)($r['origin'] ?? ''),
                'producer' => (string)($r['producer'] ?? ''),
                'storage_temp' => (string)($r['storage_temp'] ?? ''),
                'is_import' => (int)($r['is_import'] ?? 0),
                'import_docs' => (string)($r['import_docs'] ?? ''),
            ];
            $compGroups = ProductPublishGuardService::missingComplianceGroups($extForGuard);
            $missingCompliance = !empty($compGroups['compliance']) || !empty($compGroups['conditional']);
            if ($missingCompliance) {
                $counts[self::TYPE_COMPLIANCE][$bucket]++;
                $counts[self::TYPE_COMPLIANCE]['total']++;
                if ($isPending) $counts[self::TYPE_COMPLIANCE][$audit === 1 ? 'pending_audit' : 'pending_rejected']++;
                if ($isApproved) {
                    if ((int)$r['is_show'] === 1) $counts[self::TYPE_COMPLIANCE]['in_sale']++;
                    else $counts[self::TYPE_COMPLIANCE]['off_shelf']++;
                }
                if ($isPending) {
                    $missKeys = array_values(array_unique(array_merge($compGroups['compliance'], $compGroups['conditional'])));
                    $items[self::TYPE_COMPLIANCE][] = $this->makeItem([
                        'id' => $pid,
                        'type' => self::TYPE_COMPLIANCE,
                        'title' => $name !== '' ? $name : ('商品 #' . $pid),
                        'sub_title' => implode(' · ', array_merge($baseSub, ['缺合规：' . implode('/', $missKeys)])),
                        'status_text' => $statusText,
                        'time' => $time,
                        'url' => $itemUrl,
                        'route' => $itemRoute,
                    ]);
                }
            }

            // ---- 负毛利（镜像 ProductPublishGuardService::negativeProfitIssues）
            $negative = $this->isNegativeProfit($r, $skuMap[$pid] ?? [], $tierMap[$pid] ?? []);
            if ($negative) {
                $counts[self::TYPE_NEGATIVE_PROFIT][$bucket]++;
                $counts[self::TYPE_NEGATIVE_PROFIT]['total']++;
                if ($isPending) $counts[self::TYPE_NEGATIVE_PROFIT][$audit === 1 ? 'pending_audit' : 'pending_rejected']++;
                if ($isApproved) {
                    if ((int)$r['is_show'] === 1) $counts[self::TYPE_NEGATIVE_PROFIT]['in_sale']++;
                    else $counts[self::TYPE_NEGATIVE_PROFIT]['off_shelf']++;
                }
                if ($isPending) {
                    $items[self::TYPE_NEGATIVE_PROFIT][] = $this->makeItem([
                        'id' => $pid,
                        'type' => self::TYPE_NEGATIVE_PROFIT,
                        'title' => $name !== '' ? $name : ('商品 #' . $pid),
                        'sub_title' => implode(' · ', array_merge($baseSub, ['售价/档位价低于成本'])),
                        'status_text' => $statusText,
                        'time' => $time,
                        'url' => $itemUrl,
                        'route' => $itemRoute,
                    ]);
                }
            }
        }

        // 待处理条目按等待最久优先
        foreach ($items as $k => $list) {
            usort($list, function ($a, $b) {
                $ta = (int)($a['_wait_ts'] ?? 0);
                $tb = (int)($b['_wait_ts'] ?? 0);
                $ta = $ta > 0 ? $ta : PHP_INT_MAX;
                $tb = $tb > 0 ? $tb : PHP_INT_MAX;
                if ($ta !== $tb) return $ta <=> $tb;
                return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
            });
            $items[$k] = $list;
        }

        return ['counts' => $counts, 'items' => $items, 'quality' => $quality];
    }

    /**
     * 负毛利判定（与 ProductPublishGuardService::negativeProfitIssues 逐条对齐；纯计算，不查库）。
     * 口径：可见 SKU 成本>0（SKU 无成本回退商品 cost）且（对外批发价<成本 或 任一启用 restaurant 档位价<成本）；
     *       无可见 SKU 时按商品级 price/cost 兜底。
     */
    private function isNegativeProfit(array $product, array $skus, array $tiersByUnique): bool
    {
        $productCost = (float)($product['cost'] ?? 0);
        if ($skus) {
            foreach ($skus as $s) {
                $unique = (string)($s['unique'] ?? '');
                $cost = (float)($s['cost'] ?? 0);
                if ($cost <= 0) $cost = $productCost;
                if ($cost <= 0) continue;
                $skuPrice = (float)($s['price'] ?? 0);
                if ($skuPrice > 0 && $skuPrice < $cost - 0.0001) return true;
                $tiers = $tiersByUnique[$unique] ?? ($tiersByUnique[''] ?? []);
                foreach ($tiers as $t) {
                    $tp = (float)($t['price'] ?? 0);
                    if ($tp > 0 && $tp < $cost - 0.0001) return true;
                }
            }
            return false;
        }
        $price = (float)($product['price'] ?? 0);
        return $productCost > 0 && $price > 0 && $price < $productCost - 0.0001;
    }

    // ======================================================================
    // 存量体检结构
    // ======================================================================

    /**
     * @param array|null $risk analyzeProductRisk() 结果
     * @param bool       $riskErr
     * @param array      $access
     * @param string     $gen
     * @return array
     */
    private function buildStock(?array $risk, bool $riskErr, array $access, string $gen): array
    {
        $meta = [
            self::TYPE_NO_COST => [
                // P2 修复：label 不再写"在售"（含已下架 7 件）；明细见 breakdown.in_sale/off_shelf
                'label' => '在售/下架缺成本',
                'hint' => '已通过商品成本未填或为 0：在售 + 已下架；草稿另计；「待处理」只算待审/驳回',
                'url' => '/admin/meishida/product-center?filter=cost&status=approved',
                'route' => '/meishida/product-center?filter=cost&status=approved',
                'action_text' => '去查看',
            ],
            self::TYPE_COMPLIANCE => [
                'label' => '缺合规必填',
                'hint' => '已通过存量（在售 + 已下架）缺合规必填；待审/草稿/无扩展资料另计（不再把草稿算进大数）',
                'url' => '/admin/meishida/product-center?filter=compliance&status=approved',
                'route' => '/meishida/product-center?filter=compliance&status=approved',
                'action_text' => '去查看',
            ],
            self::TYPE_NEGATIVE_PROFIT => [
                'label' => '负毛利',
                'hint' => '已通过存量（在售 + 已下架）负毛利；待审/草稿/无扩展资料另计；「待处理」只算待审/驳回',
                'url' => '/admin/meishida/product-center?filter=negative&status=approved',
                'route' => '/meishida/product-center?filter=negative&status=approved',
                'action_text' => '去查看',
            ],
        ];

        $out = [];
        foreach (self::RISK_TYPES as $key) {
            $m = $meta[$key];
            $a = $access[$key] ?? [];
            $canAccess = !empty($a['can_access']);
            $note = (string)($a['access_note'] ?? '');
            if ($riskErr || $risk === null) {
                $out[$key] = [
                    'key' => $key,
                    'label' => $m['label'],
                    'count' => null,
                    'breakdown' => [],
                    'url' => $m['url'],
                    'route' => $m['route'],
                    'action_text' => $m['action_text'],
                    'can_access' => $canAccess,
                    'access_note' => $note,
                    'hint' => $m['hint'],
                    'error' => true,
                ];
                continue;
            }
            $c = $risk['counts'][$key];
            if ($key === self::TYPE_NO_COST) {
                $count = (int)$c['approved'];
                $bd = [
                    'in_sale' => (int)$c['in_sale'],
                    'off_shelf' => (int)$c['off_shelf'],
                    'approved' => (int)$c['approved'],
                    'pending' => (int)$c['pending'],
                    'draft' => (int)$c['draft'],
                    'no_ext' => (int)$c['no_ext'],
                    'total' => (int)$c['total'],
                ];
            } elseif ($key === self::TYPE_COMPLIANCE) {
                // P0-3：存量 = 已通过（在售 + 已下架）；待审/草稿/无扩展另计（避免「缺合规 257」把草稿全算）
                $count = (int)$c['approved'];
                $bd = [
                    'in_sale' => (int)$c['in_sale'],
                    'off_shelf' => (int)$c['off_shelf'],
                    'approved' => (int)$c['approved'],
                    'pending' => (int)$c['pending'],
                    'draft' => (int)$c['draft'],
                    'no_ext' => (int)$c['no_ext'],
                    'total' => (int)$c['total'],
                ];
            } else {
                // P0-3：同上，存量 = 已通过（在售 + 已下架）
                $count = (int)$c['approved'];
                $bd = [
                    'in_sale' => (int)$c['in_sale'],
                    'off_shelf' => (int)$c['off_shelf'],
                    'approved' => (int)$c['approved'],
                    'pending' => (int)$c['pending'],
                    'draft' => (int)$c['draft'],
                    'no_ext' => (int)$c['no_ext'],
                    'total' => (int)$c['total'],
                ];
            }
            $hint = $m['hint'];
            if ($key === self::TYPE_NO_COST) {
                $hint = '已通过商品成本未填或为 0：在售 ' . $bd['in_sale'] . ' + 已下架 ' . $bd['off_shelf']
                    . '；草稿 ' . $bd['draft'] . '、无扩展资料 ' . $bd['no_ext'] . ' 另计；「待处理」只算待审/驳回';
            } else {
                $hint = '已通过存量（在售 ' . $bd['in_sale'] . ' + 已下架 ' . $bd['off_shelf'] . '）；待审 ' . $bd['pending']
                    . '、草稿 ' . $bd['draft'] . '、无扩展资料 ' . $bd['no_ext'] . ' 另计（合计 ' . $bd['total'] . '）；不阻断在售';
            }
            $out[$key] = [
                'key' => $key,
                'label' => $m['label'],
                'count' => $count,
                'breakdown' => $bd,
                'url' => $m['url'],
                'route' => $m['route'],
                'action_text' => $m['action_text'],
                'can_access' => $canAccess,
                'access_note' => $note,
                'hint' => $hint,
                'error' => false,
            ];
        }

        // P0-3：质量未评分 / 质量低（扩展存量卡；不并入 stock_total 的 3 项风险合计，单列展示）
        $qExtra = [
            'unscored' => [
                'label' => '质量未评分',
                'hint' => '已通过商品尚未计算质量分（保存/通过/导入后自动计算；可运行质量回填）；在售/已下架/待审/草稿分层见明细',
                'url' => '/admin/meishida/product-center?filter=unscored&status=approved',
                'route' => '/meishida/product-center?filter=unscored&status=approved',
                'action_text' => '去查看',
                'src' => 'unscored',
            ],
            'quality_low' => [
                'label' => '质量低',
                'hint' => '已评分且质量分 < 60 的已通过商品（未评分单列，不计入质量低）；不阻断在售',
                'url' => '/admin/meishida/product-center?filter=lowquality&status=approved',
                'route' => '/meishida/product-center?filter=lowquality&status=approved',
                'action_text' => '去查看',
                'src' => 'low',
            ],
        ];
        foreach ($qExtra as $qKey => $qm) {
            $a = $access[$qKey] ?? ($access[self::TYPE_NO_COST] ?? []);
            $canAccess = !empty($a['can_access']);
            $note = (string)($a['access_note'] ?? '');
            if ($riskErr || $risk === null || !isset($risk['quality'][$qm['src']])) {
                $out[$qKey] = [
                    'key' => $qKey,
                    'label' => $qm['label'],
                    'count' => null,
                    'breakdown' => [],
                    'url' => $qm['url'],
                    'route' => $qm['route'],
                    'action_text' => $qm['action_text'],
                    'can_access' => $canAccess,
                    'access_note' => $note,
                    'hint' => $qm['hint'],
                    'error' => true,
                ];
                continue;
            }
            $qc = $risk['quality'][$qm['src']];
            $qbd = [
                'in_sale' => (int)$qc['in_sale'],
                'off_shelf' => (int)$qc['off_shelf'],
                'pending' => (int)$qc['pending'],
                'draft' => (int)$qc['draft'],
                'no_ext' => (int)$qc['no_ext'],
                'approved' => (int)$qc['approved'],
                'total' => (int)$qc['total'],
            ];
            $out[$qKey] = [
                'key' => $qKey,
                'label' => $qm['label'],
                'count' => (int)$qc['approved'],
                'breakdown' => $qbd,
                'url' => $qm['url'],
                'route' => $qm['route'],
                'action_text' => $qm['action_text'],
                'can_access' => $canAccess,
                'access_note' => $note,
                'hint' => $qm['label'] . '：在售 ' . $qbd['in_sale'] . ' + 已下架 ' . $qbd['off_shelf']
                    . '；待审 ' . $qbd['pending'] . '、草稿 ' . $qbd['draft'] . '、无扩展资料 ' . $qbd['no_ext'] . ' 另计',
                'error' => false,
            ];
        }
        return $out;
    }

    // ======================================================================
    // 工具
    // ======================================================================

    /** 构造统一任务条目（内部带 _wait_ts 供归并排序；输出前由 presentItems 剥离） */
    private function makeItem(array $data): array
    {
        $type = (string)($data['type'] ?? '');
        $out = [
            'id' => (int)($data['id'] ?? 0),
            'type' => $type,
            'type_label' => self::LABELS[$type] ?? '',
            'title' => (string)($data['title'] ?? ''),
            'sub_title' => (string)($data['sub_title'] ?? ''),
            'status_text' => (string)($data['status_text'] ?? ''),
            'time' => (string)($data['time'] ?? ''),
            'url' => (string)($data['url'] ?? ''),
            'route' => (string)($data['route'] ?? ''),
            '_wait_ts' => $this->toTs($data['time'] ?? null),
        ];
        // 仅支付告警条目附带 debug（内部码排查用；UI 不展示；见 BFF 契约 §3）
        if (!empty($data['debug']) && is_array($data['debug'])) {
            $out['debug'] = $data['debug'];
        }
        return $out;
    }

    /** 输出去掉内部字段 */
    private function presentItems(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            unset($it['_wait_ts']);
            $out[] = $it;
        }
        return $out;
    }

    /** 读取分润 V2 开关；失败按未启用处理（不阻塞其它组） */
    private function readV2Enabled(): bool
    {
        try {
            $v = Db::name('meishida_commission_config')->where('config_key', 'msd_profit_v2_enabled')->value('value');
            return (string)$v === '1';
        } catch (\Throwable $e) {
            $this->logError('v2_config', $e);
            return false;
        }
    }

    /** 统一转 Unix 秒（datetime 字符串或 >1e9 数字时间戳）；无效返回 0 */
    private function toTs($time): int
    {
        if ($time === null || $time === '' || $time === 0 || $time === '0') return 0;
        if (is_numeric($time)) {
            $n = (int)$time;
            return $n > 1000000000 ? $n : 0;
        }
        $ts = strtotime((string)$time);
        return $ts ? (int)$ts : 0;
    }

    /** 统一展示时间（数字时间戳转本地 datetime；字符串原样） */
    private function fmtTime($time): string
    {
        if ($time === null || $time === '' || $time === 0 || $time === '0') return '';
        if (is_numeric($time)) {
            $n = (int)$time;
            return $n > 1000000000 ? date('Y-m-d H:i:s', $n) : '';
        }
        return (string)$time;
    }

    private function logError(string $type, \Throwable $e): void
    {
        try {
            Log::error('[workbench] ' . $type . ' query failed: ' . $e->getMessage());
        } catch (\Throwable $ignore) {
        }
    }
}
