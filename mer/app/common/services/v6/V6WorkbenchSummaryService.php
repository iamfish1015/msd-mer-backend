<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/workbench/summary（平台工作台「今日待办」聚合，只读）
// +----------------------------------------------------------------------
// | 为什么新增（2026-12-21 老板拍板：工作台改成「运营一进来就知道今天先做哪些」）：
// |   现有 GET /v6/api/workbench 只给 4 条 todos + pending.product_audit（84），
// |   最大的积压（待审商品 84）不在「今日待办」任何一行里；旧版工作台「待办卡 + 三态 + 前 3 条 + 右侧合计」
// |   的信息架构是运营真正要用的，本接口就是它的 V6 同源数据层。
// |
// | 口径纪律（与 V6 既有页面/接口同源，不在前端重算）：
// |   ① 待审商品 / 可过三态 / 驳回待改 = V6ProductPrecheckService（与审核页 pass_summary、decideOne 闸门同源）；
// |   ② 入驻审核细分 = V6MerchantApplyService::listApplies 的 tab_counts；
// |   ③ 售后退款 = V6RefundService::platformList 的 summary（待审核 + 退款失败 = 待处理）；
// |   ④ 今日成交 / 近 7 日 = V6WorkbenchService::platform()（与工作台原 KPI 同源，含测试单三重排除）；
// |   ⑤ 缺数据一律 null + degraded[]，禁止 0 兜底；无权限的分组**不下发数字**（count=null）+ access_note。
// |
// | 未落位生产：本文件属「工作台改造-20261221」交付包，由 lead 按施工单窗口执行（php -l → USR1 → 探针）。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\services\meishida\Ai\AiBalanceService;
use think\facade\Db;

class V6WorkbenchSummaryService
{
    /** 契约版本（前端/文档/验收共用；口径变更必须升版本） */
    public const VERSION = 'wb-summary-1.0';

    /** 每张卡「前 N 条明细」 */
    public const PREVIEW_LIMIT = 3;

    /** 右侧「待处理合计」= 这 8 类（与旧版「3/8 类有待办」同口径） */
    public const GROUP_COUNT = 8;

    /** 库存预警阈值（与 V6WorkbenchService::STOCK_ALERT_THRESHOLD 一致） */
    public const STOCK_ALERT_THRESHOLD = 10;

    /** 一键通过可拿到的 id 上限（防一次返回过大；39 件场景足够） */
    public const APPROVABLE_ID_LIMIT = 200;

    /** 存量体检的必填合规 2 项（与 V6ProductService::COMPLIANCE_FIELDS 中 required=true 同字段，不另立一套） */
    private const COMPLIANCE_FIELD_KEYS = [
        'shelf_life', 'storage_temp',
    ];

    // ==================================================================
    // 平台端：待办聚合
    // ==================================================================

    /**
     * @param array $admin 当前平台管理员（V6PlatformAuthMiddleware 注入）
     * @return array
     */
    public function platform(array $admin): array
    {
        $degraded = [];

        // 1) 8 类待办卡（顺序 = 「今天先做哪类」的默认优先序）
        $groups = [
            $this->productAuditGroup($admin, $degraded),
            $this->joinGroup($admin, $degraded),
            $this->afterSaleGroup($admin, $degraded),
            $this->exceptionGroup($admin, $degraded),
            $this->zeroPayGroup($admin, $degraded),
            $this->withdrawGroup($admin, $degraded),
            $this->rfqGroup($admin, $degraded),
            $this->payAlertGroup($admin, $degraded),
        ];

        // 2) 右侧合计（只加「有权限且已知」的分组；null 不参与，避免把「未接入」算成 0）
        $pendingTotal = 0;
        $withPending = 0;
        $known = 0;
        foreach ($groups as $g) {
            if ($g['count'] === null) {
                continue;
            }
            $known++;
            if ((int)$g['count'] > 0) {
                $withPending++;
                $pendingTotal += (int)$g['count'];
            }
        }

        // 3) 经营概览（今日成交 / 订单 / 7 日趋势）——直接复用已上线工作台同源实现
        $business = $this->businessKpi($degraded);
        $health = $this->healthKpi($degraded);
        $stock = $this->stockBlock($admin, $degraded);
        $kefu = $this->kefuBlock($admin, $degraded);

        return [
            'version' => self::VERSION,
            'scope' => 'platform',
            'generated_at' => V6Support::nowString(),
            'kpi' => [
                'business' => $business,
                'health' => $health,
            ],
            'groups' => $groups,
            'totals' => [
                'pending_total' => $pendingTotal,
                'groups_with_pending' => $withPending,
                'groups_total' => self::GROUP_COUNT,
                'groups_known' => $known,
            ],
            'stock' => $stock,
            'kefu' => $kefu,
            'degraded' => array_values(array_unique($degraded)),
            'caliber' => $this->caliber(),
        ];
    }

    // ==================================================================
    // 分组构造
    // ==================================================================

    /**
     * 待审商品（三态细分 + 前 3 条明细 + 一键通过可过 ids）
     * 口径：count = 待审 + 驳回待改（与旧版「待审商品 86」一致）；三态只按待审队列算（pass_summary 口径）。
     */
    private function productAuditGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'product.audit.view');
        $g = $this->groupShell('product_pending', '待审商品', 'high', 'pending', $can, 'product.audit.view');
        $g['to'] = '/product/audit?status=1';
        $g['action_text'] = '去审核';
        $g['hint'] = '待审 N 件 + 驳回待改 M 件；可过/不可过/需确认 只按待审队列算（与审核页页头计数同源）';
        if (!$can) {
            return $g;
        }

        $pendingIds = [];
        $rejectedCount = null;
        try {
            $pendingIds = array_map('intval', Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0)->where('e.audit_status', 1)
                ->order('p.create_time', 'asc')->order('p.product_id', 'asc')
                ->column('p.product_id'));
        } catch (\Throwable $e) {
            $degraded[] = 'summary.product.pending';
        }
        try {
            $rejectedCount = (int)Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0)->where('e.audit_status', 2)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.product.rejected';
        }

        $summary = null;
        $checks = [];
        $reasons = [];
        $approvableIds = [];
        if ($pendingIds) {
            try {
                $checks = V6ProductPrecheckService::batch($pendingIds);
                // 严格相等：少算一件就不下发三态（宁可缺数字，也不许算错）
                if (count($checks) === count($pendingIds)) {
                    $summary = V6ProductPrecheckService::summarize($checks);
                    $reasonCounter = [];
                    foreach ($checks as $ck) {
                        if (!is_array($ck)) {
                            continue;
                        }
                        if ((string)($ck['approve_state'] ?? '') === V6ProductPrecheckService::STATE_APPROVABLE) {
                            $approvableIds[] = (int)($ck['product_id'] ?? 0);
                        }
                        if ((string)($ck['approve_state'] ?? '') !== V6ProductPrecheckService::STATE_REJECT) {
                            continue;
                        }
                        // 不可过原因分布（按 blocker.code 去重计件，不重复计同一件）
                        $codes = [];
                        foreach ((array)($ck['blockers'] ?? []) as $b) {
                            $code = (string)($b['code'] ?? '');
                            if ($code === '' || isset($codes[$code])) {
                                continue;
                            }
                            $codes[$code] = (string)($b['label'] ?? $code);
                        }
                        foreach ($codes as $code => $label) {
                            if (!isset($reasonCounter[$code])) {
                                $reasonCounter[$code] = ['code' => $code, 'label' => $label, 'count' => 0];
                            }
                            $reasonCounter[$code]['count']++;
                        }
                    }
                    $reasons = array_values($reasonCounter);
                    usort($reasons, static function ($a, $b) {
                        return (int)$b['count'] <=> (int)$a['count'];
                    });
                    $reasons = array_slice($reasons, 0, 6);
                } else {
                    $degraded[] = 'summary.product.precheck_partial';
                }
            } catch (\Throwable $e) {
                $degraded[] = 'summary.product.precheck';
            }
        }

        $pendingCount = count($pendingIds);
        $g['count'] = $pendingCount + (int)($rejectedCount ?? 0);
        $g['count_pending'] = $pendingCount;
        $g['count_rejected_edit'] = $rejectedCount;
        $g['breakdown'] = [
            ['key' => 'pending', 'label' => '待审', 'count' => $pendingCount, 'to' => '/product/audit?status=1'],
            ['key' => 'rejected_modify', 'label' => '驳回待改', 'count' => $rejectedCount, 'to' => '/product/audit?status=2'],
            ['key' => 'approvable', 'label' => '可过', 'count' => $summary['approvable'] ?? null, 'to' => '/product/audit?status=1&state=approvable'],
            ['key' => 'reject', 'label' => '不可过', 'count' => $summary['reject'] ?? null, 'to' => '/product/audit?status=1&state=reject'],
            ['key' => 'confirm', 'label' => '需确认', 'count' => $summary['confirm'] ?? null, 'to' => '/product/audit?status=1&state=confirm'],
        ];
        $g['pass_summary'] = $summary;
        $g['reject_reasons'] = $reasons;
        $g['approvable_ids'] = array_slice(array_values(array_filter($approvableIds)), 0, self::APPROVABLE_ID_LIMIT);
        $g['items'] = $this->productPreview($pendingIds, $checks, $degraded);
        return $g;
    }

    /** 待审商品前 N 条明细（含三态文案 + 商户名；不做 N+1） */
    private function productPreview(array $pendingIds, array $checks, array &$degraded): array
    {
        $ids = array_slice($pendingIds, 0, self::PREVIEW_LIMIT);
        if (!$ids) {
            return [];
        }
        try {
            $rows = Db::name('store_product')->whereIn('product_id', $ids)
                ->field('product_id,mer_id,store_name,price,min_price,stock,create_time')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.product.preview';
            return [];
        }
        $rank = array_flip($ids);
        usort($rows, static function ($a, $b) use ($rank) {
            return ($rank[(int)$a['product_id']] ?? 0) <=> ($rank[(int)$b['product_id']] ?? 0);
        });
        $merNames = [];
        try {
            $merIds = array_values(array_unique(array_map(static function ($r) {
                return (int)$r['mer_id'];
            }, $rows)));
            if ($merIds) {
                $merNames = Db::name('merchant')->whereIn('mer_id', $merIds)->column('mer_name', 'mer_id');
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.product.preview_mer';
        }
        $stateMap = [];
        foreach ($checks as $ck) {
            if (is_array($ck) && isset($ck['product_id'])) {
                $stateMap[(int)$ck['product_id']] = $ck;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $ck = $stateMap[$pid] ?? null;
            $price = (float)($r['min_price'] ?? 0) > 0 ? (float)$r['min_price'] : (float)($r['price'] ?? 0);
            $state = $ck !== null ? (string)($ck['approve_state'] ?? '') : '';
            $out[] = [
                'id' => $pid,
                'title' => (string)$r['store_name'],
                'mer_name' => (string)($merNames[(int)$r['mer_id']] ?? ''),
                'price' => $price > 0 ? V6Support::moneyOrNull($price) : null,
                'stock' => isset($r['stock']) ? (int)$r['stock'] : null,
                'status' => '待审',
                'status_key' => 'pending',
                'approve_state' => $state !== '' ? $state : null,
                'approve_state_text' => $ck !== null ? (string)($ck['approve_state_text'] ?? '') : null,
                'blocker_text' => $ck !== null ? (string)($ck['blocker_text'] ?? '') : '',
                'time' => (string)($r['create_time'] ?? ''),
                'to' => '/product/audit?status=1&keyword=' . rawurlencode((string)$r['store_name']),
            ];
        }
        return $out;
    }

    /** 入驻审核（待审 / 待补件 / 已通过；前 3 条明细） */
    private function joinGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'merchant.apply.view');
        $g = $this->groupShell('join', '入驻审核', 'high', 'pending', $can, 'merchant.apply.view');
        $g['to'] = '/merchant/apply?status=pending';
        $g['action_text'] = '去审核';
        $g['hint'] = '待审 + 待补件（退回补件的申请）合计；已通过只作参考，不算待办';
        if (!$can) {
            return $g;
        }
        $counts = null;
        $items = [];
        try {
            /** @var V6MerchantApplyService $svc */
            $svc = app()->make(V6MerchantApplyService::class);
            $res = $svc->listApplies([
                'page' => [1, self::PREVIEW_LIMIT],
                'sort' => ['id', 'desc'],
                'tab' => 'pending',
                'status' => '',
                'keyword' => '',
                'grade' => '',
                'region' => '',
                'stage' => 0,
                'start_time' => '',
                'end_time' => '',
                'overdue' => 0,
                'sla_hours' => 0,
            ]);
            $counts = $res['data']['tab_counts'] ?? null;
            foreach ((array)($res['data']['list'] ?? []) as $row) {
                $items[] = [
                    'id' => (int)($row['apply_id'] ?? 0),
                    'title' => (string)($row['mer_name'] ?? ''),
                    'mer_name' => (string)($row['mer_name'] ?? ''),
                    'status' => (string)($row['status_text'] ?? '待审'),
                    'status_key' => 'pending',
                    'time' => (string)($row['submit_time'] ?? $row['create_time'] ?? ''),
                    'to' => '/merchant/apply?status=pending',
                ];
            }
            foreach ((array)($res['degraded'] ?? []) as $d) {
                $degraded[] = 'summary.join.' . $d;
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.join';
        }
        $pending = $counts['pending'] ?? null;
        $returned = $counts['returned'] ?? null;
        $g['count'] = ($pending === null && $returned === null)
            ? null
            : (int)($pending ?? 0) + (int)($returned ?? 0);
        $g['breakdown'] = [
            ['key' => 'pending', 'label' => '待审核', 'count' => $pending, 'to' => '/merchant/apply?status=pending'],
            ['key' => 'returned', 'label' => '待补件', 'count' => $returned, 'to' => '/merchant/apply?status=returned'],
            ['key' => 'approved', 'label' => '已通过', 'count' => $counts['approved'] ?? null, 'to' => '/merchant/apply?status=approved'],
        ];
        $g['items'] = $items;
        return $g;
    }

    /** 售后 / 退款（待审核 + 退款失败 = 待处理） */
    private function afterSaleGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'order.refund.audit') || $this->can($admin, 'order.view');
        $g = $this->groupShell('after_sale', '售后/退款', 'high', 'pending', $can, 'order.refund.audit|order.view');
        $g['to'] = '/order/refund?status=0';
        $g['action_text'] = '去处理';
        $g['hint'] = '待处理 = 待审核 + 已同意但退款失败；退款中/已退款只作参考';
        if (!$can) {
            return $g;
        }
        $summary = null;
        try {
            /** @var V6RefundService $svc */
            $svc = app()->make(V6RefundService::class);
            $res = $svc->platformList(['page' => 1, 'pageSize' => 1, 'status' => 'all']);
            if (!empty($res['error'])) {
                $degraded[] = 'summary.after_sale.params';
            } else {
                $summary = $res['summary'] ?? null;
                foreach ((array)($res['degraded'] ?? []) as $d) {
                    $degraded[] = 'summary.after_sale.' . $d;
                }
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.after_sale';
        }
        $pending = $summary['pending_count'] ?? null;
        $failed = $summary['refund_failed_count'] ?? null;
        $g['count'] = ($pending === null && $failed === null) ? null : (int)($pending ?? 0) + (int)($failed ?? 0);
        $g['breakdown'] = [
            ['key' => 'pending', 'label' => '待审核', 'count' => $pending, 'to' => '/order/aftersale'],
            ['key' => 'refund_failed', 'label' => '退款失败', 'count' => $failed, 'to' => '/order/refund?status=-1'],
            ['key' => 'refunded', 'label' => '已退款', 'count' => $summary['refunded_count'] ?? null, 'to' => '/order/refund?status=2'],
        ];
        $g['items'] = [];
        return $g;
    }

    /** 履约异常（V6 无列表接口 → 用配送看板的异常记录同源口径） */
    private function exceptionGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'fulfill.exception.handle') || $this->can($admin, 'fulfill.board.view');
        $g = $this->groupShell('logistics_exception', '履约异常', 'high', 'pending', $can, 'fulfill.exception.handle|fulfill.board.view');
        $g['to'] = '/fulfill/exceptions?status=0';
        $g['action_text'] = '去处理';
        $g['hint'] = '未结案的配送异常（与配送看板「异常」区块同源）';
        if (!$can) {
            return $g;
        }
        $count = null;
        try {
            // status: 0 待处理 / 1 处理中 / 2 已处理 / 3 已关闭（与 eb_msd_logistics_exception.status 一致）
            $count = (int)Db::name('msd_logistics_exception')->whereIn('status', [0, 1])->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.logistics_exception';
        }
        $g['count'] = $count;
        $g['breakdown'] = [
            ['key' => 'pending', 'label' => '待处理', 'count' => $count, 'to' => '/fulfill/exceptions?status=0'],
        ];
        $g['items'] = [];
        return $g;
    }

    /** 0 元待确认（未支付 0 元单：与订单列表同表口径） */
    private function zeroPayGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'order.view');
        $g = $this->groupShell('zero_pay', '0元待确认', 'medium', 'pending', $can, 'order.view');
        $g['to'] = '/order/list';
        $g['action_text'] = '去查看';
        $g['hint'] = '实付 0 元且未退款的订单（需要人工确认是否真实成交）';
        if (!$can) {
            return $g;
        }
        $count = null;
        try {
            $count = (int)Db::name('store_order')
                ->where('pay_price', '<=', 0)->where('is_del', 0)->where('status', '<>', -1)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.zero_pay';
        }
        $g['count'] = $count;
        $g['breakdown'] = [['key' => 'pending', 'label' => '待确认', 'count' => $count, 'to' => '/order/list']];
        $g['items'] = [];
        return $g;
    }

    /** 提现待审核（eb_meishida_withdraw.status=0 待审核） */
    private function withdrawGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'profit.settle.view');
        $g = $this->groupShell('withdraw', '提现待审核', 'medium', 'pending', $can, 'profit.settle.view');
        $g['to'] = '/finance/withdraw?status=0';
        $g['action_text'] = '去审核';
        $g['hint'] = '商户提现单里状态为「待审核」的笔数';
        if (!$can) {
            return $g;
        }
        $count = null;
        try {
            $count = (int)Db::name('meishida_withdraw')->where('status', 0)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.withdraw';
        }
        $g['count'] = $count;
        $g['breakdown'] = [['key' => 'pending', 'label' => '待审核', 'count' => $count, 'to' => '/finance/withdraw?status=0']];
        $g['items'] = [];
        return $g;
    }

    /** 求购待处理（V6 无求购页 → 只给数不下发链接，标 available=false） */
    private function rfqGroup(array $admin, array &$degraded): array
    {
        $g = $this->groupShell('rfq', '求购待处理', 'medium', 'pending', true, '');
        $g['to'] = '';
        $g['action_text'] = '';
        $g['available'] = false;
        $g['hint'] = '求购（采购需求）后台页还没开通，此项只报数、不能点进去';
        $g['access_note'] = 'V6 还没有求购（采购需求）后台页（P1 待开发）';
        // 求购状态码沿用 eb_meishida_rfq.status：2=待报价处理/3=报价中/5=已成交/6=已关闭；
        // 口径不确定的状态**不猜** → 报 null + degraded，等求购页上线再收敛口径。
        $g['count'] = null;
        $degraded[] = 'summary.rfq.not_wired';
        $g['breakdown'] = [];
        $g['items'] = [];
        return $g;
    }

    /** 支付告警（已接入 V6 支付监控页；待处理 + 待人工补单 = 今日待办） */
    private function payAlertGroup(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'pay.monitor.view');
        $g = $this->groupShell('pay_alert', '支付告警', 'high', 'pending', $can, 'pay.monitor.view');
        $g['to'] = '/pay-monitor?status=0';
        $g['action_text'] = '去处理';
        $g['hint'] = '待处理 + 待人工补单的支付异常告警；已恢复 / 已忽略只作参考';
        if (!$can) {
            return $g;
        }
        $repoClass = '\\app\\common\\repositories\\meishida\\MeishidaPayAlertRepository';
        try {
            /** @var \app\common\repositories\meishida\MeishidaPayAlertRepository $repo */
            $repo = app()->make($repoClass);
            if (!$repo->ready()) {
                $degraded[] = 'summary.pay_alert.not_ready';
                return $g;
            }
            $counts = [];
            $rows = Db::name('meishida_pay_alert')->field('status, COUNT(*) AS c')->group('status')->select()->toArray();
            foreach ($rows as $r) {
                $counts[(int)$r['status']] = (int)$r['c'];
            }
            $pending = $counts[0] ?? 0;
            $manual = $counts[1] ?? 0;
            $recovered = $counts[2] ?? 0;
            $g['count'] = $pending + $manual;
            $g['breakdown'] = [
                ['key' => 'pending', 'label' => '待处理', 'count' => $pending, 'to' => '/pay-monitor?status=0'],
                ['key' => 'manual', 'label' => '待人工补单', 'count' => $manual, 'to' => '/pay-monitor?status=1'],
                ['key' => 'recovered', 'label' => '已恢复', 'count' => $recovered, 'to' => '/pay-monitor?status=2'],
            ];
            $bizText = ['order' => '商城订单', 'groupbuy' => '社区团购'];
            $preview = Db::name('meishida_pay_alert')->whereIn('status', [0, 1])
                ->field('alert_id,out_trade_no,biz_type,alert_type,errmsg,status,last_fail_time')
                ->order('status desc, last_fail_time desc')
                ->limit(self::PREVIEW_LIMIT)->select()->toArray();
            $items = [];
            foreach ($preview as $r) {
                $status = (int)$r['status'];
                $type = (string)$r['alert_type'];
                $typeText = $repoClass::TYPE_TEXT[$type] ?? $type;
                $sn = trim((string)$r['out_trade_no']);
                $biz = (string)$r['biz_type'];
                $items[] = [
                    'id' => (int)$r['alert_id'],
                    'title' => ($sn !== '' ? $sn : '无业务单号') . ' · ' . $typeText,
                    'merName' => $bizText[$biz] ?? '支付异常',
                    'status' => $repoClass::STATUS_TEXT[$status] ?? '',
                    'statusKey' => $status === 1 ? 'manual' : 'pending',
                    'approve_state' => null,
                    'approve_state_text' => null,
                    'blocker_text' => (string)$r['errmsg'],
                    'price' => null,
                    'stock' => null,
                    'time' => (string)$r['last_fail_time'],
                    'to' => '/pay-monitor?alert_id=' . (int)$r['alert_id'],
                ];
            }
            $g['items'] = $items;
        } catch (\Throwable $e) {
            $degraded[] = 'summary.pay_alert';
            $g['count'] = null;
            $g['breakdown'] = [];
            $g['items'] = [];
        }
        return $g;
    }

    // ==================================================================
    // KPI：经营 / 系统健康
    // ==================================================================

    /** 经营概览（今日成交 / 订单 / 待发 / 待审 / 库存预警 / 售后 / 今日新增 / 7 日趋势） */
    private function businessKpi(array &$degraded): array
    {
        $out = [
            'today_gmv' => null,
            'today_orders' => null,
            'order_ship' => null,
            'product_pending' => null,
            'product_approvable' => null,
            'stock_alert' => null,
            'after_sale_pending' => null,
            'today_new_merchants' => null,
            'today_new_products' => null,
            'trend7' => [],
        ];
        // 今日成交 / 订单 / 7 日趋势：复用已上线工作台同源实现（含测试单三重排除）
        try {
            /** @var V6WorkbenchService $wb */
            $wb = app()->make(V6WorkbenchService::class);
            $p = $wb->platform();
            $out['today_gmv'] = $p['today']['gmv'] ?? null;
            $out['today_orders'] = $p['today']['order_count'] ?? null;
            $out['trend7'] = array_map(static function ($d) {
                return [
                    'date' => (string)($d['date'] ?? ''),
                    'order_count' => (int)($d['order_count'] ?? 0),
                    'gmv' => (string)($d['gmv'] ?? '0.00'),
                ];
            }, (array)($p['trend7'] ?? []));
            foreach ((array)($p['degraded'] ?? []) as $d) {
                $degraded[] = 'summary.kpi.' . $d;
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.business';
        }

        // 待发货订单（与商户工作台/todo 桶一致：paid=1 且 status in (0,9,20)）
        try {
            $out['order_ship'] = (int)Db::name('store_order')->where('paid', 1)->where('is_del', 0)
                ->whereIn('status', [0, 9, 20])->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.order_ship';
        }

        // 待审商品 + 可过（与待审商品卡同源口径：待审队列 pass_summary）
        try {
            $ids = array_map('intval', Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0)->where('e.audit_status', 1)->column('p.product_id'));
            $out['product_pending'] = count($ids);
            $checks = $ids ? V6ProductPrecheckService::batch($ids) : [];
            if (count($checks) === count($ids)) {
                $s = V6ProductPrecheckService::summarize($checks);
                $out['product_approvable'] = (int)($s['approvable'] ?? 0);
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.product';
        }

        // 库存预警（平台全站在售商品 stock <= 阈值）
        try {
            $out['stock_alert'] = (int)Db::name('store_product')->where('is_del', 0)
                ->where('status', 1)->where('is_show', 1)
                ->where('stock', '<=', self::STOCK_ALERT_THRESHOLD)->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.stock_alert';
        }

        // 售后待处理（待审核 + 退款失败）
        try {
            /** @var V6RefundService $rs */
            $rs = app()->make(V6RefundService::class);
            $r = $rs->platformList(['page' => 1, 'pageSize' => 1, 'status' => 'all']);
            $s = $r['summary'] ?? null;
            if ($s !== null) {
                $out['after_sale_pending'] = (int)($s['pending_count'] ?? 0) + (int)($s['refund_failed_count'] ?? 0);
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.after_sale';
        }

        // 今日新增商户 / 商品（真实 0 是统计值，不是兜底）
        [$start, $end] = V6Support::todayRange();
        try {
            $out['today_new_merchants'] = (int)Db::name('merchant')->whereBetween('create_time', [$start, $end])->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.new_merchants';
        }
        try {
            $out['today_new_products'] = (int)Db::name('store_product')->where('is_del', 0)
                ->whereBetween('create_time', [$start, $end])->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.kpi.new_products';
        }
        return $out;
    }

    /**
     * 系统健康（老板 2026-12-21 确认的 6 项）
     * 诚实边界：接口错误/慢请求/定时任务状态目前**没有数据源**（V6 没有访问日志/任务监控接口），
     * 一律 null + degraded + sources 说明，不用 0 冒充「一切正常」。
     */
    private function healthKpi(array &$degraded): array
    {
        $out = [
            'api_error_1h' => null,
            'slow_request_pct' => null,
            'ai_balance' => null,
            'ai_balance_level' => null,
            'notice_fail_24h' => null,
            'cron_status' => null,
            'pending_alert' => null,
            'sources' => [],
        ];
        // 近 1h 写接口失败数（eb_meishida_v6_write_log 是唯一有「接口结果」的落地表；读接口没有日志，故明写「写操作」）
        try {
            $since = date('Y-m-d H:i:s', time() - 3600);
            $out['api_error_1h'] = (int)Db::name('meishida_v6_write_log')
                ->where('create_time', '>=', $since)
                ->whereRaw('(http_status >= 400 OR (err_msg IS NOT NULL AND err_msg <> ""))')
                ->count();
            $out['sources']['api_error_1h'] = '近 1 小时写操作失败数（eb_meishida_v6_write_log；读接口无访问日志，不含）';
        } catch (\Throwable $e) {
            $degraded[] = 'summary.health.api_error';
        }

        // AI 余额（复用已上线 /v6/api/ai/balance 同一个 service）
        try {
            /** @var AiBalanceService $ai */
            $ai = app()->make(AiBalanceService::class);
            $a = $ai->summary();
            $out['ai_balance'] = $a['available'] ?? null;
            $out['ai_balance_level'] = $a['level'] ?? null;
            $out['sources']['ai_balance'] = '阿里云余额检查任务（每 2 小时一次）';
        } catch (\Throwable $e) {
            $degraded[] = 'summary.health.ai_balance';
        }

        // 近 24h 通知发送失败数（真实发送失败，不含 skip_disabled/skip_no_openid）
        try {
            $since = date('Y-m-d H:i:s', time() - 86400);
            $out['notice_fail_24h'] = (int)Db::name('meishida_notify_log')
                ->where('create_time', '>=', $since)->where('result', 'fail_exception')->count();
            $out['sources']['notice_fail_24h'] = '近 24 小时 result=fail_exception 的通知条数';
        } catch (\Throwable $e) {
            $degraded[] = 'summary.health.notice';
        }

        // 待处理告警（支付监控：待处理 + 待人工补单，与「支付告警」卡同源）
        try {
            $repo = app()->make('\\app\\common\\repositories\\meishida\\MeishidaPayAlertRepository');
            if ($repo->ready()) {
                $out['pending_alert'] = (int)$repo->countActionNeeded();
                $out['sources']['pending_alert'] = '支付监控里待处理 + 待人工补单的告警数';
            } else {
                $degraded[] = 'summary.health.pending_alert';
            }
        } catch (\Throwable $e) {
            $degraded[] = 'summary.health.pending_alert';
        }

        // 没有数据源的三项：明说没接入（不写 0）
        $out['sources']['slow_request_pct'] = '未接入：V6 没有访问日志/耗时统计，暂显示「—」';
        $out['sources']['cron_status'] = '未接入：定时任务状态在 1Panel，没有查询接口，暂显示「—」';
        $degraded[] = 'summary.health.slow_request_not_wired';
        $degraded[] = 'summary.health.cron_not_wired';
        return $out;
    }

    // ==================================================================
    // 存量体检（长期治理项，不算今日待办）
    // ==================================================================

    /**
     * 客服消息（独立工作流，不混进「待办卡」）
     * ------------------------------------------------------------------
     * 2026-12-22 客服体系 P0（Linf「采纳，客服体系采纳执行」）——口径与工作台/会话列表/顶栏同源：
     *   platform          买家待回复：mer_id=0 的会话里 **最后一条消息是买家** 的会话数（≠未读会话数！）
     *   merchant          商户侧待回复：有效商户（eb_merchant.is_del=0）里最后一条是买家的会话数
     *   overdue           超时未回：上面两者之一里，最后一条买家消息已等 > 120 分钟的会话数
     *   merchant_history  历史会话（只读）：商户已下线的会话总数（只读噪音，不再当待办）
     *
     * 为什么改：旧口径是「有未读的会话数」——运营点开（置读）但没回，未读归零、待回消失，
     * 这是漏回风险最大的一处（挑刺清单 淘-3 / 拍板 D3）。新口径只看「谁最后说话」，与已读无关。
     * 表 = eb_store_service_user + eb_store_service_log（send_type：0=买家 1=客服）。
     * 新键（platform_need_reply_sessions 等）优先；旧键保留并填同一值，老前端不会白屏。
     */
    private function kefuBlock(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'kefu.view');
        $threshold = 120;
        $out = [
            'can_access' => $can,
            /* 新口径键（2026-12-22 起前端优先读这三个） */
            'platform_need_reply_sessions' => null,
            'merchant_need_reply_sessions' => null,
            'overdue_need_reply_sessions' => null,
            'merchant_history_sessions' => null,
            /* 兼容旧键：填同一个值，老前端仍能渲染 */
            'platform_unread_sessions' => null,
            'merchant_unread_sessions' => null,
            'overdue_sessions' => null,
            'merchant_history_unread_sessions' => null,
            'overdue_threshold_minutes' => $threshold,
            'access_note' => $can ? '' : '缺少权限码：kefu.view',
            'hint' => '待回复 = 买家最后一条消息我们还没回（与已读无关）；超时未回 = 待回复且超过 2 小时；历史会话 = 品牌已下线，只能看不能回',
        ];
        if (!$can) {
            return $out;
        }
        $table = Db::name('store_service_user')->getTable();
        $logTable = Db::name('store_service_log')->getTable();
        $merTable = Db::name('merchant')->getTable();
        $cutoff = date('Y-m-d H:i:s', time() - $threshold * 60);
        /* 会话维度子查询：一个 (mer_id,uid) 一行，带最后一条消息 id 与时间 */
        $sessionBase = function (string $queueCond) use ($table) {
            return "SELECT s.mer_id, s.uid, MAX(s.last_log_id) last_log_id, MAX(s.last_time) last_time"
                . " FROM {$table} s WHERE {$queueCond} GROUP BY s.mer_id, s.uid";
        };
        $activeCond = "s.mer_id > 0 AND EXISTS (SELECT 1 FROM {$merTable} m WHERE m.mer_id = s.mer_id AND m.is_del = 0)";
        $platformCond = 's.mer_id = 0';
        $historyCond = "s.mer_id > 0 AND NOT EXISTS (SELECT 1 FROM {$merTable} m WHERE m.mer_id = s.mer_id AND m.is_del = 0)";
        $needReplySql = function (string $queueCond) use ($sessionBase, $logTable) {
            return "SELECT COUNT(*) AS c FROM (" . $sessionBase($queueCond) . ") t"
                . " INNER JOIN {$logTable} l ON l.service_log_id = t.last_log_id WHERE l.send_type = 0";
        };
        /* 超时未回 = **平台队列**里待回复且已等 > 120 分钟的会话数。
         * 为什么只算平台队列：这个数字的落地链接是 /kefu/workbench?queue=platform&state=overdue，
         * 卡片数字必须等于点进去的列表条数（验收 A1），把商户会话混进来就会「卡片 2 条、进去 1 条」。 */
        $overdueSql = "SELECT COUNT(*) AS c FROM ("
            . $sessionBase($platformCond) . ") t"
            . " INNER JOIN {$logTable} l ON l.service_log_id = t.last_log_id"
            . " WHERE l.send_type = 0 AND t.last_time < ?";
        $historySql = "SELECT COUNT(*) AS c FROM (" . $sessionBase($historyCond) . ") t";
        $queries = [
            'platform_need_reply_sessions' => [$needReplySql($platformCond), []],
            'merchant_need_reply_sessions' => [$needReplySql($activeCond), []],
            'overdue_need_reply_sessions' => [$overdueSql, [$cutoff]],
            'merchant_history_sessions' => [$historySql, []],
        ];
        $vals = [];
        foreach ($queries as $k => $pair) {
            try {
                $rows = Db::query($pair[0], $pair[1]);
                $vals[$k] = (int)($rows[0]['c'] ?? 0);
            } catch (\Throwable $e) {
                $degraded[] = 'summary.kefu.' . $k;
            }
        }
        foreach ($vals as $k => $v) {
            $out[$k] = $v;
        }
        /* 旧键 → 同一值（历史键名里带 unread，但口径已改为「待回 / 历史总数」，改名不改数） */
        $out['platform_unread_sessions'] = $vals['platform_need_reply_sessions'] ?? null;
        $out['merchant_unread_sessions'] = $vals['merchant_need_reply_sessions'] ?? null;
        $out['overdue_sessions'] = $vals['overdue_need_reply_sessions'] ?? null;
        $out['merchant_history_unread_sessions'] = $vals['merchant_history_sessions'] ?? null;
        return $out;
    }

    /**
     * 存量体检：只看「已通过（audit_status=3）」的存量商品（与旧版口径一致：不阻断在售、不计入待办）。
     * 条件与 V6ProductService::applyRiskFilter() 一一对应（同一套字段/边界），不另立口径。
     */
    private function stockBlock(array $admin, array &$degraded): array
    {
        $can = $this->can($admin, 'product.manage.view');
        $keys = [
            'no_cost' => ['label' => '缺成本', 'to' => '/product/list?status=1', 'note' => '已通过商品成本未填或为 0（不阻断在售）'],
            'compliance' => ['label' => '缺合规必填', 'to' => '/product/list?status=1', 'note' => '已通过商品缺必填 2 项（保质期 / 储存温度；其余合规字段含包装图均为选填，不计入此项）'],
            'negative_profit' => ['label' => '负毛利', 'to' => '/product/list?status=1', 'note' => '已通过商品售价低于成本'],
            'quality_unrated' => ['label' => '质量未评分', 'to' => '/product/list?status=1', 'note' => '已通过商品质量分未评'],
            'quality_low' => ['label' => '质量低', 'to' => '/product/list?status=1', 'note' => '已通过商品质量分 1–59'],
        ];
        $out = [
            'can_access' => $can,
            'scope_total' => null,
            'scope' => '已通过审核的商品（含在售与已下架）',
            'items' => [],
            'access_note' => $can ? '' : '缺少权限码：product.manage.view',
        ];
        $out['total'] = null; // 说明：各项可重叠（同一件既缺成本又缺合规），故不给「合计」，只给各项 + scope_total
        if (!$can) {
            foreach ($keys as $k => $meta) {
                $out['items'][] = ['key' => $k, 'label' => $meta['label'], 'count' => null, 'to' => $meta['to'], 'note' => $meta['note']];
            }
            return $out;
        }

        $base = function () {
            return Db::name('store_product')->alias('p')
                ->join('meishida_product_ext e', 'e.product_id = p.product_id')
                ->where('p.is_del', 0)->where('e.audit_status', 3);
        };
        $complianceSql = [];
        foreach (self::COMPLIANCE_FIELD_KEYS as $f) {
            if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $f)) {
                continue;
            }
            $complianceSql[] = "e.`{$f}` IS NULL OR TRIM(e.`{$f}`) = ''";
        }

        $counts = [
            'no_cost' => function () use ($base) {
                return (int)$base()->whereRaw('(p.cost IS NULL OR p.cost <= 0)')->count();
            },
            'compliance' => function () use ($base, $complianceSql) {
                return $complianceSql ? (int)$base()->whereRaw('(' . implode(' OR ', $complianceSql) . ')')->count() : null;
            },
            'negative_profit' => function () use ($base) {
                return (int)$base()->whereRaw('(p.cost > 0 AND IF(p.min_price > 0, p.min_price, p.price) < p.cost)')->count();
            },
            'quality_unrated' => function () use ($base) {
                return (int)$base()->where('e.quality_score', 0)->count();
            },
            'quality_low' => function () use ($base) {
                return (int)$base()->where('e.quality_score', '>', 0)->where('e.quality_score', '<', 60)->count();
            },
        ];
        try {
            $out['scope_total'] = (int)$base()->count();
        } catch (\Throwable $e) {
            $degraded[] = 'summary.stock.scope_total';
        }
        foreach ($keys as $k => $meta) {
            $c = null;
            try {
                $c = $counts[$k]();
            } catch (\Throwable $e) {
                $degraded[] = 'summary.stock.' . $k;
            }
            $out['items'][] = [
                'key' => $k,
                'label' => $meta['label'],
                'count' => $c,
                'to' => $meta['to'],
                'note' => $meta['note'],
                'scope_total' => $out['scope_total'],
            ];
        }
        return $out;
    }

    // ==================================================================
    // 公共
    // ==================================================================

    /** 分组骨架（口径文案/权限说明统一在这里，避免 8 处分叉） */
    private function groupShell(string $key, string $label, string $severity, string $kind, bool $can, string $perm): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'count' => null,
            'count_pending' => null,
            'severity' => $severity,
            'kind' => $kind,
            'items' => [],
            'breakdown' => [],
            'pass_summary' => null,
            'reject_reasons' => [],
            'approvable_ids' => [],
            'to' => '',
            'action_text' => '',
            'can_access' => $can,
            'access_note' => $can ? '' : '缺少权限码：' . $perm,
            'available' => true,
            'hint' => '',
            'error' => false,
        ];
    }

    /** 权限判定（fail-closed：判定异常按无权限处理） */
    private function can(array $admin, string $code): bool
    {
        if ($code === '') {
            return true;
        }
        try {
            /** @var V6PlatformPermService $perm */
            $perm = app()->make(V6PlatformPermService::class);
            return (bool)$perm->can($admin, $code);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 口径声明（前端「数据计算方式」折叠区直接渲染） */
    private function caliber(): array
    {
        return [
            'generated_at' => '服务端生成时间（北京时间），不是浏览器时间',
            'product_pending' => '待审商品、驳回待改与可过三态都来自商品审核队列，与审核页计数同源',
            'join' => '入驻审核：待审核 + 待补件',
            'after_sale' => '售后/退款：待审核 + 已同意但退款失败',
            'logistics_exception' => '履约异常：尚未结案的配送异常',
            'pay_alert' => '支付告警：待处理 + 待人工补单的告警数',
            'stock' => '存量体检只统计已通过审核的商品（含在售与已下架），不阻断在售、不计入今日待办',
            'kefu' => '客服消息：买家待回复 / 商户侧待回复 / 超时未回 / 历史会话（只读）。'
                . '待回复 = 该会话最后一条消息是买家发的（与是否已读无关）；'
                . '超时未回 = 待回复且等待超过 120 分钟；历史会话只读、不计入待回复。',
            'health' => '没有数据源的健康项显示「—」，不用 0 冒充正常',
            'missing' => '缺数据一律显示「—」，不用 0 冒充；无权限的类别不下发数字',
            'version' => self::VERSION,
        ];
    }
}
