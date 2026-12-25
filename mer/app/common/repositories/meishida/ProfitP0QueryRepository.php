<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：只读查询仓储（P0 七张表 + 订单分润快照 + 订单商品行）
// +----------------------------------------------------------------------
// | 纪律（红线）：
// |   ① **只 SELECT**：本类不写 profit_bill / profit_bill_item（T2 独占写入），也不写任何 P0 表；
// |   ② 金额出参统一整数分（*_cents），null 保留 null（禁止 0 兜底，见 03 §0.3）；
// |   ③ 账期一律按 order_profit.create_time 归期（与 T2 ProfitBillDraftRepository 同口径）；
// |   ④ 排除测试单：is_test=1 / profit.test_order_ids / 测试商户（13/46）；
// |   ⑤ 排序字段走白名单，绝不拼接未校验字段。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\v6\finance\ProfitP0Caliber;
use think\facade\Db;

class ProfitP0QueryRepository
{
    public const T_BILL = 'meishida_profit_bill';
    public const T_ITEM = 'meishida_profit_bill_item';
    public const T_LOCK = 'meishida_profit_lock';
    public const T_DISPUTE = 'meishida_profit_dispute';
    public const T_ADJUST = 'meishida_profit_adjust';
    public const T_RATE_VERSION = 'meishida_profit_rate_version';
    public const T_PLAN = 'meishida_profit_plan';
    public const T_LINE = 'meishida_profit_line';
    public const T_CHANGE = 'meishida_profit_change';
    public const T_ORDER_PROFIT = 'meishida_order_profit';
    public const T_ORDER_PRODUCT = 'store_order_product';
    public const T_COST_DETAIL = 'meishida_order_cost_detail';

    /** 排序白名单（账单列表） */
    public const BILL_SORT = ['period', 'bill_no', 'payable_amount', 'order_count', 'create_time', 'bill_id'];

    /** 业务侧应排除的测试商户（与现网 profit 口径一致） */
    public const TEST_MER_IDS = [13, 46];

    // ==================================================================
    // 账单（profit_bill / profit_bill_item）
    // ==================================================================

    /**
     * 账单头分页
     * @param array $f period, subject_type, mer_id, status, rate_version, keyword, sort, order
     */
    public function billPage(array $f, int $page, int $size): array
    {
        $q = Db::name(self::T_BILL);
        if (!empty($f['period'])) $q->where('period', (string)$f['period']);
        if (!empty($f['subject_type'])) $q->where('subject_type', (string)$f['subject_type']);
        if (!empty($f['mer_id'])) $q->where('mer_id', (int)$f['mer_id']);
        if (isset($f['status']) && $f['status'] !== '' && $f['status'] !== 'all') $q->where('status', (int)$f['status']);
        if (!empty($f['rate_version'])) {
            $rv = (int)$f['rate_version'];
            // 命中版本区间即算（本期跨版本时 min<=rv<=max）
            $q->where(function ($w) use ($rv) {
                $w->where('rate_version_min', '<=', $rv)->where('rate_version_max', '>=', $rv);
            });
        }
        if (!empty($f['keyword'])) {
            $kw = (string)$f['keyword'];
            $q->where(function ($w) use ($kw) {
                $w->whereLike('bill_no', '%' . $kw . '%')
                    ->whereOr('identity_label', 'like', '%' . $kw . '%');
            });
        }
        $count = (int)(clone $q)->count();
        [$sort, $dir] = $this->sortOf($f, self::BILL_SORT, 'period');
        $rows = $q->order($sort, $dir)->order('bill_id', 'desc')
            ->page(max(1, $page), $this->size($size))->select()->toArray();

        $ids = array_map('intval', array_column($rows, 'bill_id'));
        $disputeCount = $this->disputeCountOfBills($ids);
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->billView($r, (int)($disputeCount[(int)$r['bill_id']] ?? 0));
        }
        return ['count' => $count, 'list' => $list];
    }

    /** 账单头 + 明细 + 汇总（不存在 → NOT_FOUND，跨主体一律 404 不泄露存在性） */
    public function billDetail(int $billId): array
    {
        $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        if (!$bill) {
            throw ProfitP0Caliber::err('NOT_FOUND', '账单不存在', 404, 'bill_id', ['resource' => 'bill', 'id' => $billId]);
        }
        $items = Db::name(self::T_ITEM)->where('bill_id', $billId)
            ->order('order_id', 'asc')->order('item_id', 'asc')->select()->toArray();

        $sum = ['item_cents' => 0, 'gross_cents' => 0, 'platform_cents' => 0, 'line_cents' => 0,
            'distributor_cents' => 0, 'staff_cents' => 0, 'merchant_cents' => 0, 'rounding_cents' => 0];
        $out = [];
        foreach ($items as $it) {
            $c = ProfitP0Caliber::cents($it['amount']);
            $sum['item_cents'] += $c;
            $sum['gross_cents'] += ProfitP0Caliber::cents($it['gross_amount']);
            $st = (string)$it['subject_type'];
            if ($st === 'platform') $sum['platform_cents'] += $c;
            if ($st === 'merchant') $sum['merchant_cents'] += $c;
            if ($st === 'distributor') { $sum['distributor_cents'] += $c; $sum['line_cents'] += $c; }
            if ($st === 'staff') { $sum['staff_cents'] += $c; $sum['line_cents'] += $c; }
            if ((int)$it['is_rounding'] === 1) $sum['rounding_cents'] += $c;
            $out[] = $this->itemView($it);
        }
        $disputes = $this->disputesOfBill($billId);

        $billView = $this->billView($bill, count($disputes));
        $billView['settle_status'] = ((int)$bill['settle_id'] > 0) ? 'generated' : null;
        $billView['settle_id'] = (int)$bill['settle_id'];
        $billView['lock_id'] = (int)$bill['lock_id'];
        $billView['confirmed_by'] = (string)$bill['confirmed_by'];
        $billView['remark'] = (string)$bill['remark'];

        return [
            'bill' => $billView,
            'items' => $out,
            'summary' => [
                'item_cents' => $sum['item_cents'],
                'gross_cents' => $sum['gross_cents'],
                'platform_fee_cents' => $sum['platform_cents'],
                'line_fee_cents' => $sum['line_cents'],
                'distributor_fee_cents' => $sum['distributor_cents'],
                'staff_fee_cents' => $sum['staff_cents'],
                'merchant_net_cents' => $sum['merchant_cents'],
                'rounding_cents' => $sum['rounding_cents'],
                'payable_cents' => ProfitP0Caliber::cents($bill['payable_amount']),
                'balanced' => ProfitP0Caliber::cents($bill['payable_amount']) === $sum['item_cents'],
                'degraded' => $this->degradedOf((string)$bill['degraded']),
            ],
            'disputes' => $disputes,
        ];
    }

    /** 已生成账单的主体集合（供 plan/对账用） */
    public function billsOfPeriod(string $period, array $opts = []): array
    {
        $q = Db::name(self::T_BILL)->where('period', $period);
        if (!empty($opts['subject_type'])) $q->where('subject_type', (string)$opts['subject_type']);
        if (!empty($opts['mer_id'])) $q->where('mer_id', (int)$opts['mer_id']);
        return $q->order('bill_id', 'asc')->select()->toArray();
    }

    /** 账期聚合（扎账锁 bill_hash_root / 金额合计用） */
    public function periodAggregate(string $period): array
    {
        $row = Db::name(self::T_BILL)->where('period', $period)
            ->field('COUNT(*) AS bill_count, COALESCE(SUM(payable_amount),0) AS amount_total')
            ->find();
        $hashes = Db::name(self::T_BILL)->where('period', $period)
            ->order('bill_no', 'asc')->column('version_hash');
        $detail = Db::name(self::T_ITEM)->where('bill_period', $period)->count();
        return [
            'bill_count' => (int)($row['bill_count'] ?? 0),
            'amount_total_cents' => ProfitP0Caliber::cents($row['amount_total'] ?? 0),
            'detail_count' => (int)$detail,
            'hashes' => array_values(array_filter(array_map('strval', (array)$hashes))),
        ];
    }

    /** 商户视角账单分页（只能看本店） */
    public function merchantBillPage(int $merId, array $f, int $page, int $size): array
    {
        $f['mer_id'] = $merId;
        // 商户端只回「商户主体」账单：平台主体账单含全平台口径、职人主体账单是职人的收入单，
        // 都不属于商户可见范围（04 §10 权限交叉表 / 03 §2.4）。
        $f['subject_type'] = 'merchant';
        return $this->billPage($f, $page, $size);
    }

    /** 商户视角账单详情（他店 → 404 不泄露存在性，03 §2.4） */
    public function merchantBillDetail(int $merId, int $billId): array
    {
        $bill = Db::name(self::T_BILL)->where('bill_id', $billId)->find();
        // 只允许「本商户的商户主体账单」；平台主体 / 职人主体 / 他店 一律 404
        if (!$bill || (int)$bill['mer_id'] !== $merId || (string)$bill['subject_type'] !== 'merchant') {
            throw ProfitP0Caliber::err('NOT_FOUND', '账单不存在', 404, 'bill_id', ['resource' => 'bill', 'id' => $billId]);
        }
        return $this->billDetail($billId);
    }

    /** 职人/业务员视角账单（subjeect_type + subject_id=uid，只读本人） */
    public function subjectBillPage(string $subjectType, int $uid, array $f, int $page, int $size): array
    {
        $q = Db::name(self::T_BILL)->where('subject_type', $subjectType)->where('subject_id', (string)$uid);
        if (!empty($f['period'])) $q->where('period', (string)$f['period']);
        $count = (int)(clone $q)->count();
        $rows = $q->order('period', 'desc')->page(max(1, $page), $this->size($size))->select()->toArray();
        $list = [];
        foreach ($rows as $r) $list[] = $this->billView($r, $this->disputeCountOfBills([(int)$r['bill_id']])[(int)$r['bill_id']] ?? 0);
        return ['count' => $count, 'list' => $list];
    }

    // ==================================================================
    // 比例版本（profit_rate_version）
    // ==================================================================

    public function rateVersionPage(array $f, int $page, int $size): array
    {
        $q = Db::name(self::T_RATE_VERSION);
        if (!empty($f['scope_type'])) $q->where('scope_type', (string)$f['scope_type']);
        if (!empty($f['mer_id'])) $q->where('mer_id', (int)$f['mer_id']);
        if (isset($f['line_id']) && $f['line_id'] !== '' && $f['line_id'] !== null) $q->where('line_id', (int)$f['line_id']);
        if (!empty($f['period'])) {
            [$s, $e] = ProfitP0Caliber::periodRange((string)$f['period']);
            $q->whereBetweenTime('effective_at', $s . ' 00:00:00', $e . ' 23:59:59');
        }
        $count = (int)(clone $q)->count();
        $rows = $q->order('rate_version_id', 'desc')->page(max(1, $page), $this->size($size))->select()->toArray();
        $list = [];
        foreach ($rows as $r) $list[] = $this->rateVersionView($r);
        return ['count' => $count, 'list' => $list];
    }

    public function rateVersionDetail(int $id): array
    {
        $row = Db::name(self::T_RATE_VERSION)->where('rate_version_id', $id)->find();
        if (!$row) {
            throw ProfitP0Caliber::err('NOT_FOUND', '比例版本不存在', 404, 'rate_version_id', ['resource' => 'rate_version', 'id' => $id]);
        }
        $prev = Db::name(self::T_RATE_VERSION)
            ->where('scope_type', (string)$row['scope_type'])->where('mer_id', (int)$row['mer_id'])
            ->where('line_id', (int)$row['line_id'])->where('version_no', '<', (int)$row['version_no'])
            ->order('version_no', 'desc')->find();
        $next = Db::name(self::T_RATE_VERSION)
            ->where('scope_type', (string)$row['scope_type'])->where('mer_id', (int)$row['mer_id'])
            ->where('line_id', (int)$row['line_id'])->where('version_no', '>', (int)$row['version_no'])
            ->order('version_no', 'asc')->find();
        $used = Db::name(self::T_ITEM)->where('rate_version', $id)->count();
        return [
            'version' => $this->rateVersionView($row),
            'prev' => $prev ? $this->rateVersionView($prev) : null,
            'next' => $next ? $this->rateVersionView($next) : null,
            'diff' => $prev ? [
                'platform_rate' => ProfitP0Caliber::rate((float)$row['platform_rate'] - (float)$prev['platform_rate']),
                'line_rate' => ProfitP0Caliber::rate((float)$row['line_rate'] - (float)$prev['line_rate']),
                'merchant_rate' => ProfitP0Caliber::rate((float)$row['merchant_rate'] - (float)$prev['merchant_rate']),
            ] : null,
            'affected_item_count' => (int)$used,
        ];
    }

    /** 某商户当前生效的自然单版本 */
    public function currentNatural(int $merId): ?array
    {
        $row = $this->currentVersion('natural', $merId, 0);
        return $row ? $this->rateVersionView($row) : null;
    }

    public function currentVersion(string $scope, int $merId, int $lineId = 0): ?array
    {
        return Db::name(self::T_RATE_VERSION)
            ->where('scope_type', $scope)->where('mer_id', $merId)->where('line_id', $lineId)
            ->where('effective_at', '<=', date('Y-m-d H:i:s'))
            ->order('effective_at', 'desc')->order('version_no', 'desc')->find() ?: null;
    }

    // ==================================================================
    // 扎账锁 / 调整项 / 争议
    // ==================================================================

    public function lockList(string $year = ''): array
    {
        $q = Db::name(self::T_LOCK)->where('scope_type', 'all')->where('scope_id', 0);
        if ($year !== '') $q->whereLike('period', $year . '-%');
        $rows = $q->order('period', 'desc')->select()->toArray();
        $list = [];
        foreach ($rows as $r) $list[] = $this->lockView($r);
        return $list;
    }

    public function lockRow(string $period, string $scope = 'all', int $scopeId = 0): ?array
    {
        $row = Db::name(self::T_LOCK)->where('period', $period)->where('scope_type', $scope)->where('scope_id', $scopeId)->find();
        return $row ? $this->lockView($row) : null;
    }

    public function adjustPage(array $f, int $page, int $size): array
    {
        $q = Db::name(self::T_ADJUST);
        if (!empty($f['period'])) $q->where('period', (string)$f['period']);
        if (!empty($f['subject_type'])) $q->where('subject_type', (string)$f['subject_type']);
        if (!empty($f['mer_id'])) $q->where('mer_id', (int)$f['mer_id']);
        if (isset($f['status']) && $f['status'] !== '' && $f['status'] !== 'all') $q->where('status', (int)$f['status']);
        if (!empty($f['adjust_type'])) $q->where('adjust_type', (string)$f['adjust_type']);
        $count = (int)(clone $q)->count();
        $rows = $q->order('adjust_id', 'desc')->page(max(1, $page), $this->size($size))->select()->toArray();
        $list = [];
        foreach ($rows as $r) $list[] = $this->adjustView($r);
        return ['count' => $count, 'list' => $list];
    }

    public function disputePage(array $f, int $page, int $size): array
    {
        $q = Db::name(self::T_DISPUTE);
        if (!empty($f['period'])) $q->where('period', (string)$f['period']);
        if (!empty($f['subject_type'])) $q->where('subject_type', (string)$f['subject_type']);
        if (!empty($f['mer_id'])) $q->where('mer_id', (int)$f['mer_id']);
        if (!empty($f['bill_id'])) $q->where('bill_id', (int)$f['bill_id']);
        if (!empty($f['subject_id'])) $q->where('subject_id', (string)$f['subject_id']);
        if (isset($f['status']) && $f['status'] !== '' && $f['status'] !== 'all') $q->where('status', (int)$f['status']);
        $count = (int)(clone $q)->count();
        $rows = $q->order('dispute_id', 'desc')->page(max(1, $page), $this->size($size))->select()->toArray();
        $list = [];
        foreach ($rows as $r) $list[] = $this->disputeView($r);
        return ['count' => $count, 'list' => $list];
    }

    public function disputesOfBill(int $billId): array
    {
        $rows = Db::name(self::T_DISPUTE)->where('bill_id', $billId)->order('dispute_id', 'desc')->select()->toArray();
        $list = [];
        foreach ($rows as $r) $list[] = $this->disputeView($r);
        return $list;
    }

    public function disputeCountOfBills(array $billIds): array
    {
        $billIds = array_values(array_filter(array_map('intval', $billIds)));
        if (!$billIds) return [];
        $out = [];
        foreach (array_chunk($billIds, 500) as $chunk) {
            $rows = Db::name(self::T_DISPUTE)->whereIn('bill_id', $chunk)
                ->field('bill_id,COUNT(*) AS c')->group('bill_id')->select()->toArray();
            foreach ($rows as $r) $out[(int)$r['bill_id']] = (int)$r['c'];
        }
        return $out;
    }

    // ==================================================================
    // 商户「我的分润方案」
    // ==================================================================

    public function merchantPlan(int $merId): array
    {
        $plan = Db::name(self::T_PLAN)->where('mer_id', $merId)->find();
        $natural = $this->currentNatural($merId);

        $lineRows = Db::name(self::T_LINE)->where('mer_id', $merId)
            ->whereIn('ratio_status', ['active', 'suspended'])->order('line_id', 'asc')->select()->toArray();
        $lines = [];
        foreach ($lineRows as $line) {
            $scope = ((string)($line['line_type'] ?? 'distributor') === 'sales') ? 'staff' : 'line';
            $ver = ((int)($line['rate_version_id'] ?? 0) > 0)
                ? Db::name(self::T_RATE_VERSION)->where('rate_version_id', (int)$line['rate_version_id'])->find()
                : $this->currentVersion($scope, $merId, (int)$line['line_id']);
            $rate = $ver ? (float)$ver['line_rate'] : 0.0;
            $pRate = $ver ? (float)$ver['platform_rate'] : 0.0;
            $mRate = $ver ? (float)$ver['merchant_rate'] : (float)($line['merchant_rate'] ?? 0);
            $lines[] = [
                'line_id' => (int)$line['line_id'],
                'line_type' => (string)($line['line_type'] ?? 'distributor'),
                'line_type_text' => ((string)($line['line_type'] ?? '') === 'sales') ? '内部业务员' : '分销职人',
                'subject_name' => (string)($line['distributor_name'] ?? ''),
                'staff_id' => (int)($line['staff_id'] ?? 0),
                'uid' => (int)($line['distributor_uid'] ?? 0),
                'platform_rate' => ProfitP0Caliber::rate($pRate),
                'line_rate' => ProfitP0Caliber::rate($rate),
                'merchant_rate' => ProfitP0Caliber::rate($mRate),
                'ratio_status' => (string)($line['ratio_status'] ?? 'active'),
                'status_text' => ['draft' => '草稿', 'pending' => '待审', 'active' => '生效中', 'suspended' => '已暂停', 'terminated' => '已终止'][(string)($line['ratio_status'] ?? 'active')] ?? '',
                'start_at' => $line['start_at'] ?? null,
                'end_at' => $line['end_at'] ?? null,
                'rate_version' => $ver ? (int)$ver['rate_version_id'] : 0,
                'rate_effective_at' => $ver['effective_at'] ?? ($line['rate_effective_at'] ?? null),
                'rate_display' => ProfitP0Caliber::rateDisplay(
                    ((string)($line['line_type'] ?? '') === 'sales') ? 'staff' : 'distributor',
                    (string)($line['line_type'] ?? 'distributor'),
                    $rate,
                    null,
                    $ver['effective_at'] ?? null
                ),
            ];
        }

        $pending = Db::name(self::T_CHANGE)->where('mer_id', $merId)
            ->whereIn('status', [0, 1])->order('change_id', 'desc')->find();

        return [
            'mer_id' => $merId,
            'mode' => (string)($plan['mode'] ?? 'new'),
            'mode_text' => ((string)($plan['mode'] ?? 'new') === 'legacy') ? '旧规则模型' : '合作线模型',
            'natural' => $natural ? [
                'platform_rate' => ProfitP0Caliber::rate($natural['platform_rate']),
                'line_rate' => ProfitP0Caliber::rate($natural['line_rate']),
                'merchant_rate' => ProfitP0Caliber::rate($natural['merchant_rate']),
                'rate_version' => (int)$natural['rate_version_id'],
                'rate_effective_at' => $natural['effective_at'],
                'rate_display' => ProfitP0Caliber::rateDisplay('merchant', 'natural', (float)$natural['merchant_rate'], null, $natural['effective_at']),
            ] : null,
            'lines' => $lines,
            'limits' => [
                'platform_rate_max' => ProfitP0Caliber::rate(ProfitP0Caliber::PLATFORM_MAX),
                'line_rate_max' => ProfitP0Caliber::rate(ProfitP0Caliber::LINE_MAX),
                'merchant_rate_min' => ProfitP0Caliber::rate(ProfitP0Caliber::MERCHANT_MIN),
                'total_rate_max' => ProfitP0Caliber::rate(ProfitP0Caliber::SUM_MAX),
            ],
            'effective_mode' => 'immediate',
            'pending_change' => $pending ? $this->changeCard($pending) : null,
        ];
    }

    /** 平台发起的待确认变更卡（商户端） */
    public function merchantPendingChanges(int $merId): array
    {
        $rows = Db::name(self::T_CHANGE)->where('mer_id', $merId)
            ->where('status', 1)->order('change_id', 'desc')->limit(50)->select()->toArray();
        $list = [];
        foreach ($rows as $r) {
            $card = $this->changeCard($r);
            $card['before'] = $this->jsonOf($r['before_json'] ?? '');
            $card['after'] = $this->jsonOf($r['after_json'] ?? '');
            $card['diff'] = $this->jsonOf($r['diff_json'] ?? '');
            $card['read_at'] = null;
            $card['source'] = (string)($r['source'] ?? '');
            $card['applicant_type'] = (string)($r['applicant_type'] ?? '');
            $list[] = $card;
        }
        return $list;
    }

    public function changeRow(int $changeId): ?array
    {
        return Db::name(self::T_CHANGE)->where('change_id', $changeId)->find() ?: null;
    }

    // ==================================================================
    // 商品维度：销售 / 成本 / 分润 / 毛利（03 §6，给 fe-price-profit-display）
    // ==================================================================

    /**
     * 按商品聚合（订单级金额按订单内商品 total_price 占比分摊，残差落在最大行 → 保证「商品求和 == 账单」）
     *
     * @param array $f product_id?, sku_unique?, period(YYYY-MM), date_from/date_to, mer_id?
     * @return array{period:string,products:array,totals:array,orders:int,degraded:array}
     */
    public function productSummary(array $f): array
    {
        $degraded = [];
        $period = (string)($f['period'] ?? '');
        if ($period !== '') {
            [$start, $end] = ProfitP0Caliber::periodRange($period);
        } else {
            $start = (string)($f['date_from'] ?? date('Y-m-01'));
            $end = (string)($f['date_to'] ?? date('Y-m-t'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
                throw ProfitP0Caliber::err('PARAM_INVALID', 'period 或 date_from/date_to 不合法', 400, 'period');
            }
            $period = substr($start, 0, 7);
        }

        $q = Db::name(self::T_ORDER_PROFIT)
            ->whereBetweenTime('create_time', $start . ' 00:00:00', $end . ' 23:59:59')
            ->where('is_test', 0)->whereIn('status', [1, 2]);
        if (!empty($f['mer_id'])) $q->where('mer_id', (int)$f['mer_id']);
        // 注意：order_profit 没有 line_type 列（只有 line_id/line_status/staff_uid），
        // 线类型按 staff_uid>0 → sales，否则 line_id>0 → distributor，否则 natural（与 T2 lineTypeOf 同口径）
        $orders = $q->field('id,order_id,mer_id,staff_uid,settle_amount,profit_amount,cost_amount,cost_module_amount,'
            . 'platform_fee,distributor_fee,merchant_gross,rate_version,platform_rate,distributor_rate,merchant_rate,'
            . 'line_id,line_status,pending_verify_reason')
            ->order('id', 'asc')->select()->toArray();

        $orderIds = array_map('intval', array_column($orders, 'order_id'));
        $productLines = [];
        foreach (array_chunk(array_values(array_unique($orderIds)), 500) as $chunk) {
            $rows = Db::name(self::T_ORDER_PRODUCT)->whereIn('order_id', $chunk)
                ->field('order_id,product_id,product_num,total_price,settlement_price,cost')->select()->toArray();
            foreach ($rows as $r) $productLines[(int)$r['order_id']][] = $r;
        }
        // 商品名（缺商品行时降级，不静默补 0）
        $productIds = [];
        foreach ($productLines as $rows) foreach ($rows as $r) $productIds[(int)$r['product_id']] = true;
        $names = [];
        if ($productIds) {
            foreach (array_chunk(array_keys($productIds), 500) as $chunk) {
                try {
                    $rows = Db::name('store_product')->whereIn('product_id', $chunk)->field('product_id,store_name')->select()->toArray();
                    foreach ($rows as $r) $names[(int)$r['product_id']] = (string)($r['store_name'] ?? '');
                } catch (\Throwable $e) {
                    $degraded[] = 'product_name_unavailable';
                }
            }
        }
        // 尾差行（账单明细 is_rounding=1）按订单归集
        $roundingByOrder = [];
        try {
            $rows = Db::name(self::T_ITEM)->where('is_rounding', 1)
                ->where('bill_period', $period)
                ->field('order_id,SUM(amount) AS s')->group('order_id')->select()->toArray();
            foreach ($rows as $r) $roundingByOrder[(int)$r['order_id']] = ProfitP0Caliber::cents($r['s']);
        } catch (\Throwable $e) {
            $degraded[] = 'rounding_unavailable';
        }

        $agg = [];
        $orderCountSeen = 0;
        foreach ($orders as $o) {
            $orderId = (int)$o['order_id'];
            $lines = $productLines[$orderId] ?? [];
            if (!$lines) {
                // 无商品行：整单记入 product_id=0（“未归属商品”），不丢弃
                $lines = [[
                    'order_id' => $orderId, 'product_id' => 0, 'product_num' => 0,
                    'total_price' => (float)$o['settle_amount'], 'settlement_price' => (float)$o['settle_amount'], 'cost' => 0,
                ]];
                $degraded[] = 'order_product_missing';
            }
            $orderCountSeen++;
            $weights = [];
            $sumWeight = 0.0;
            foreach ($lines as $i => $l) {
                $w = (float)($l['total_price'] ?? 0);
                if ($w <= 0) $w = (float)($l['settlement_price'] ?? 0);
                if ($w <= 0) $w = (float)($l['product_num'] ?? 0);
                if ($w <= 0) $w = 1.0;
                $weights[$i] = $w;
                $sumWeight += $w;
            }
            // 分摊：前 n-1 行 round，最后一行取残差 —— 保证 Σ商品 == 整单
            $alloc = [];
            $fields = ['settle_amount' => 'settle', 'profit_amount' => 'gross',
                'cost_amount' => 'supply', 'platform_fee' => 'platform',
                'distributor_fee' => 'line', 'merchant_gross' => 'merchant'];
            $acc = [];
            $n = count($lines);
            foreach ($fields as $col => $key) {
                $total = ProfitP0Caliber::cents($o[$col] ?? 0);
                $acc[$key] = 0;
                $alloc[$key] = [];
                $idx = 0;
                foreach ($lines as $i => $l) {
                    $idx++;
                    if ($idx === $n) {
                        $alloc[$key][$i] = $total - $acc[$key];
                    } else {
                        $v = (int)round($total * ($weights[$i] / $sumWeight));
                        $alloc[$key][$i] = $v;
                        $acc[$key] += $v;
                    }
                }
            }
            $rounding = (int)($roundingByOrder[$orderId] ?? 0);
            foreach ($lines as $i => $l) {
                $pid = (int)$l['product_id'];
                if (!empty($f['product_id']) && $pid !== (int)$f['product_id']) continue;
                if (!isset($agg[$pid])) {
                    $agg[$pid] = ['product_id' => $pid, 'product_name' => $names[$pid] ?? '',
                        'order_count' => 0, 'qty' => 0,
                        'pay_cents' => 0, 'settle_cents' => 0,
                        'supply_cents' => 0, 'delivery_cents' => 0, 'packing_cents' => 0,
                        'gross_cents' => 0, 'platform_cents' => 0, 'distributor_cents' => 0,
                        'staff_cents' => 0, 'merchant_net_cents' => 0, 'rounding_cents' => 0,
                        'zero_profit_count' => 0, 'degraded' => []];
                }
                $a = &$agg[$pid];
                $a['order_count'] += 1;
                $a['qty'] += (int)($l['product_num'] ?? 0);
                $a['settle_cents'] += $alloc['settle'][$i];
                $a['pay_cents'] += $alloc['settle'][$i];
                $a['supply_cents'] += $alloc['supply'][$i];
                $a['gross_cents'] += $alloc['gross'][$i];
                $a['platform_cents'] += $alloc['platform'][$i];
                $isStaff = ((int)($o['staff_uid'] ?? 0) > 0);
                if ($isStaff) $a['staff_cents'] += $alloc['line'][$i];
                else $a['distributor_cents'] += $alloc['line'][$i];
                $a['merchant_net_cents'] += $alloc['merchant'][$i];
                $a['rounding_cents'] += $rounding;
                if ($alloc['gross'][$i] <= 0) $a['zero_profit_count'] += 1;
                if (!empty($o['pending_verify_reason'])) $a['degraded'][(string)$o['pending_verify_reason']] = true;
                unset($a);
            }
        }
        // 成本项（运费/打包）：order_cost_detail 已确认行；未确认 → degraded（不补 0）
        $costByOrder = [];
        try {
            $rows = Db::name(self::T_COST_DETAIL)->whereIn('order_id', array_values(array_unique($orderIds)))
                ->whereIn('item_type', ['delivery', 'packing'])->where('bearer', 'merchant')
                ->field('order_id,item_type,SUM(amount) AS s,MIN(audit_status) AS st')
                ->group('order_id,item_type')->select()->toArray();
            foreach ($rows as $r) {
                $costByOrder[(int)$r['order_id']][(string)$r['item_type']] = [
                    'cents' => ProfitP0Caliber::cents($r['s']),
                    'confirmed' => ((int)$r['st'] === 2),
                ];
            }
        } catch (\Throwable $e) {
            $degraded[] = 'cost_detail_unavailable';
        }
        // 成本按商品分摊（同比例法，与上面同源）
        foreach ($orders as $o) {
            $orderId = (int)$o['order_id'];
            $lines = $productLines[$orderId] ?? [];
            if (!$lines) continue;
            $weights = [];
            $sumWeight = 0.0;
            foreach ($lines as $i => $l) {
                $w = (float)($l['total_price'] ?? 0);
                if ($w <= 0) $w = (float)($l['product_num'] ?? 0);
                if ($w <= 0) $w = 1.0;
                $weights[$i] = $w;
                $sumWeight += $w;
            }
            $n = count($lines);
            foreach (['delivery', 'packing'] as $type) {
                $info = $costByOrder[$orderId][$type] ?? null;
                if ($info === null || !$info['confirmed']) {
                    $degraded[] = $type . '_cost_missing';
                    continue;
                }
                $total = (int)$info['cents'];
                $acc = 0;
                $idx = 0;
                foreach ($lines as $i => $l) {
                    $idx++;
                    $pid = (int)$l['product_id'];
                    if (!empty($f['product_id']) && $pid !== (int)$f['product_id']) continue;
                    if (!isset($agg[$pid])) continue;
                    $v = ($idx === $n) ? ($total - $acc) : (int)round($total * ($weights[$i] / $sumWeight));
                    $acc += $v;
                    $agg[$pid][$type === 'delivery' ? 'delivery_cents' : 'packing_cents'] += $v;
                }
            }
        }

        $products = [];
        $totals = ['product_count' => 0, 'order_count' => 0, 'qty' => 0, 'pay_cents' => 0, 'settle_cents' => 0,
            'supply_cents' => 0, 'delivery_cents' => 0, 'packing_cents' => 0, 'cost_total_cents' => 0,
            'gross_cents' => 0, 'platform_cents' => 0, 'distributor_cents' => 0, 'staff_cents' => 0,
            'merchant_net_cents' => 0, 'rounding_cents' => 0, 'zero_profit_count' => 0];
        foreach ($agg as $a) {
            $a['product_name'] = (string)($a['product_name'] ?? '');
            $a['cost_total_cents'] = $a['supply_cents'] + $a['delivery_cents'] + $a['packing_cents'];
            $a['degraded'] = array_keys((array)$a['degraded']);
            $products[] = $a;
            $totals['product_count']++;
            $totals['qty'] += $a['qty'];
            foreach (['pay_cents', 'settle_cents', 'supply_cents', 'delivery_cents', 'packing_cents',
                'gross_cents', 'platform_cents', 'distributor_cents', 'staff_cents', 'merchant_net_cents',
                'rounding_cents', 'zero_profit_count'] as $k) {
                $totals[$k] += $a[$k];
            }
            $totals['cost_total_cents'] += $a['cost_total_cents'];
        }
        $totals['order_count'] = $orderCountSeen;
        $totals['product_count'] = count($products);
        usort($products, static function ($x, $y) {
            return $y['settle_cents'] <=> $x['settle_cents'];
        });

        // 比例块（当前生效自然单 + 本期用到的线版本）
        $rateBlock = ['natural' => null, 'lines' => []];
        if (!empty($f['mer_id'])) {
            $nat = $this->currentNatural((int)$f['mer_id']);
            if ($nat) {
                $rateBlock['natural'] = [
                    'platform_rate' => ProfitP0Caliber::rate($nat['platform_rate']),
                    'merchant_rate' => ProfitP0Caliber::rate($nat['merchant_rate']),
                    'rate_version' => (int)$nat['rate_version_id'],
                    'rate_display' => ProfitP0Caliber::rateDisplay('merchant', 'natural', (float)$nat['merchant_rate'], null, $nat['effective_at']),
                ];
            }
        }
        $seenRateVersions = [];
        foreach ($orders as $o) {
            $rv = (int)($o['rate_version'] ?? 0);
            if ($rv <= 0 || isset($seenRateVersions[$rv])) continue;
            $seenRateVersions[$rv] = true;
            $ver = Db::name(self::T_RATE_VERSION)->where('rate_version_id', $rv)->find();
            if (!$ver) { $degraded[] = 'rate_version_missing'; continue; }
            $prev = Db::name(self::T_RATE_VERSION)
                ->where('scope_type', (string)$ver['scope_type'])->where('mer_id', (int)$ver['mer_id'])
                ->where('line_id', (int)$ver['line_id'])->where('version_no', '<', (int)$ver['version_no'])
                ->order('version_no', 'desc')->find();
            $subject = ((string)$ver['scope_type'] === 'line') ? 'distributor' : (((string)$ver['scope_type'] === 'staff') ? 'staff' : 'platform');
            $rateBlock['lines'][] = [
                'line_type' => (string)$ver['scope_type'],
                'line_rate' => ProfitP0Caliber::rate($ver['line_rate']),
                'platform_rate' => ProfitP0Caliber::rate($ver['platform_rate']),
                'merchant_rate' => ProfitP0Caliber::rate($ver['merchant_rate']),
                'rate_version' => $rv,
                'effective_at' => $ver['effective_at'],
                'rate_display' => ProfitP0Caliber::rateDisplay(
                    $subject,
                    (string)$ver['scope_type'],
                    $subject === 'platform' ? (float)$ver['platform_rate'] : (float)$ver['line_rate'],
                    $prev ? (float)($subject === 'platform' ? $prev['platform_rate'] : $prev['line_rate']) : null,
                    (string)$ver['effective_at']
                ),
            ];
        }

        return [
            'period' => $period,
            'range' => [$start, $end],
            'products' => $products,
            'totals' => $totals,
            'rate' => $rateBlock,
            'degraded' => array_values(array_unique($degraded)),
        ];
    }

    // ==================================================================
    // 视图归一（HTTP 出参形状）
    // ==================================================================

    public function billView(array $r, int $disputeCount = 0): array
    {
        $now = date('Y-m-d H:i:s');
        $deadline = $r['dispute_deadline'] ?? null;
        return [
            'bill_id' => (int)$r['bill_id'],
            'bill_no' => (string)$r['bill_no'],
            'period' => (string)$r['period'],
            'period_start' => (string)$r['period_start'],
            'period_end' => (string)$r['period_end'],
            'subject_type' => (string)$r['subject_type'],
            'subject_text' => ProfitP0Caliber::SUBJECT_TEXT[(string)$r['subject_type']] ?? '',
            'subject_id' => (string)$r['subject_id'],
            'mer_id' => (int)$r['mer_id'],
            'identity_label' => (string)$r['identity_label'],
            'order_count' => (int)$r['order_count'],
            'gmv_cents' => ProfitP0Caliber::cents($r['gmv_amount']),
            'gross_cents' => ProfitP0Caliber::cents($r['gross_amount']),
            'cost_supply_cents' => ProfitP0Caliber::cents($r['cost_supply_amount']),
            'cost_delivery_cents' => ProfitP0Caliber::cents($r['cost_delivery_amount']),
            'cost_packing_cents' => ProfitP0Caliber::cents($r['cost_packing_amount']),
            'platform_fee_cents' => ProfitP0Caliber::cents($r['platform_fee_amount']),
            'line_fee_cents' => ProfitP0Caliber::cents($r['line_fee_amount']),
            'distributor_fee_cents' => ProfitP0Caliber::cents($r['distributor_fee_amount']),
            'staff_fee_cents' => ProfitP0Caliber::cents($r['staff_fee_amount']),
            'merchant_net_cents' => ProfitP0Caliber::cents($r['merchant_net_amount']),
            'rounding_cents' => ProfitP0Caliber::cents($r['rounding_amount']),
            'refund_cents' => ProfitP0Caliber::cents($r['refund_amount']),
            'adjust_cents' => ProfitP0Caliber::cents($r['adjust_amount']),
            'payable_cents' => ProfitP0Caliber::cents($r['payable_amount']),
            'status' => (int)$r['status'],
            'status_text' => ProfitP0Caliber::text(ProfitP0Caliber::BILL_STATUS_TEXT, $r['status']),
            'rate_version_mixed' => ((int)$r['rate_version_mixed'] === 1),
            'rate_version_min' => (int)$r['rate_version_min'],
            'rate_version_max' => (int)$r['rate_version_max'],
            'version_hash' => (string)$r['version_hash'],
            'version_no' => (int)$r['version_no'],
            'dispute_count' => $disputeCount,
            'dispute_deadline' => $deadline,
            'confirm_deadline' => $r['confirm_deadline'] ?? null,
            'dispute_overdue' => ($deadline !== null && $deadline !== '' && $now > $deadline),
            'generated_at' => $r['generated_at'] ?? null,
            'confirmed_at' => $r['confirmed_at'] ?? null,
            'create_time' => $r['create_time'] ?? null,
            'degraded' => $this->degradedOf((string)($r['degraded'] ?? '')),
        ];
    }

    public function itemView(array $it): array
    {
        return [
            'item_id' => (int)$it['item_id'],
            'bill_id' => (int)$it['bill_id'],
            'order_id' => (int)$it['order_id'],
            'mer_id' => (int)$it['mer_id'],
            'line_id' => (int)$it['line_id'],
            'line_type' => (string)$it['line_type'],
            'subject_type' => (string)$it['subject_type'],
            'subject_id' => (string)$it['subject_id'],
            'subject_text' => ProfitP0Caliber::SUBJECT_TEXT[(string)$it['subject_type']] ?? '',
            'rate_version' => (int)$it['rate_version'],
            'rate_effective_at' => $it['rate_effective_at'] ?? null,
            'platform_rate' => ProfitP0Caliber::rate($it['platform_rate']),
            'line_rate' => ProfitP0Caliber::rate($it['line_rate']),
            'merchant_rate' => ProfitP0Caliber::rate($it['merchant_rate']),
            'rate_display' => (string)$it['rate_display'],
            'gross_cents' => ProfitP0Caliber::cents($it['gross_amount']),
            'base_cents' => ProfitP0Caliber::cents($it['base_amount']),
            'amount_cents' => ProfitP0Caliber::cents($it['amount']),
            'amount' => ProfitP0Caliber::money($it['amount']),
            'direction' => (int)$it['direction'],
            'is_rounding' => ((int)$it['is_rounding'] === 1),
            'source' => (string)$it['source'],
            'create_time' => $it['create_time'] ?? null,
        ];
    }

    public function rateVersionView(array $r): array
    {
        return [
            'rate_version_id' => (int)$r['rate_version_id'],
            'scope_type' => (string)$r['scope_type'],
            'scope_text' => ['natural' => '自然单', 'line' => '合作线', 'staff' => '业务员', 'global' => '平台全局'][(string)$r['scope_type']] ?? '',
            'mer_id' => (int)$r['mer_id'],
            'line_id' => (int)$r['line_id'],
            'version_no' => (int)$r['version_no'],
            'platform_rate' => ProfitP0Caliber::rate($r['platform_rate']),
            'line_rate' => ProfitP0Caliber::rate($r['line_rate']),
            'merchant_rate' => ProfitP0Caliber::rate($r['merchant_rate']),
            'effective_mode' => (string)$r['effective_mode'],
            'effective_at' => $r['effective_at'] ?? null,
            'source_type' => (string)$r['source_type'],
            'source_id' => (int)$r['source_id'],
            'status' => (int)$r['status'],
            'status_text' => ((int)$r['status'] === 1) ? '生效' : '被取代',
            'remark' => (string)($r['remark'] ?? ''),
            'create_time' => $r['create_time'] ?? null,
        ];
    }

    public function lockView(array $r): array
    {
        $now = date('Y-m-d H:i:s');
        $refreeze = $r['refreeze_deadline'] ?? null;
        return [
            'lock_id' => (int)$r['lock_id'],
            'period' => (string)$r['period'],
            'scope_type' => (string)$r['scope_type'],
            'scope_id' => (int)$r['scope_id'],
            'status' => (int)$r['status'],
            'status_text' => ProfitP0Caliber::text(ProfitP0Caliber::LOCK_STATUS_TEXT, $r['status']),
            'lock_at' => $r['lock_at'] ?? null,
            'locked_at' => $r['locked_at'] ?? null,
            'locked_by' => (int)$r['locked_by'],
            'freeze_change_at' => $r['freeze_change_at'] ?? null,
            'notice_at' => $r['notice_at'] ?? null,
            'preview_at' => $r['preview_at'] ?? null,
            'detail_count' => (int)$r['detail_count'],
            'bill_count' => (int)$r['bill_count'],
            'amount_total_cents' => ProfitP0Caliber::cents($r['amount_total']),
            'bill_hash_root' => (string)$r['bill_hash_root'],
            'unlock_count' => (int)$r['unlock_count'],
            'unlocked_at' => $r['unlocked_at'] ?? null,
            'unlocked_by' => (int)$r['unlocked_by'],
            'unlock_checker' => (int)$r['unlock_checker'],
            'unlock_reason' => (string)$r['unlock_reason'],
            'refreeze_deadline' => $refreeze,
            'refreeze_required' => ((int)$r['status'] === 3 && $refreeze !== null && $now <= $refreeze),
            'is_annual_final' => ((int)$r['is_annual_final'] === 1),
            'remark' => (string)$r['remark'],
            'create_time' => $r['create_time'] ?? null,
            'update_time' => $r['update_time'] ?? null,
        ];
    }

    public function adjustView(array $r): array
    {
        return [
            'adjust_id' => (int)$r['adjust_id'],
            'adjust_no' => (string)$r['adjust_no'],
            'period' => (string)$r['period'],
            'target_period' => (string)$r['target_period'],
            'subject_type' => (string)$r['subject_type'],
            'subject_id' => (string)$r['subject_id'],
            'mer_id' => (int)$r['mer_id'],
            'order_id' => (int)$r['order_id'],
            'adjust_type' => (string)$r['adjust_type'],
            'adjust_type_text' => ProfitP0Caliber::text(ProfitP0Caliber::ADJUST_TYPE_TEXT, $r['adjust_type']),
            'amount_cents' => ProfitP0Caliber::cents($r['amount']),
            'reason' => (string)$r['reason'],
            'source_type' => (string)$r['source_type'],
            'source_ref' => (int)$r['source_ref'],
            'rate_version' => (int)$r['rate_version'],
            'status' => (int)$r['status'],
            'status_text' => ProfitP0Caliber::text(ProfitP0Caliber::ADJUST_STATUS_TEXT, $r['status']),
            'audit_remark' => (string)($r['audit_remark'] ?? ''),
            'create_time' => $r['create_time'] ?? null,
        ];
    }

    public function disputeView(array $r): array
    {
        $now = date('Y-m-d H:i:s');
        $deadline = $r['deadline_at'] ?? null;
        return [
            'dispute_id' => (int)$r['dispute_id'],
            'dispute_no' => (string)$r['dispute_no'],
            'bill_id' => (int)$r['bill_id'],
            'period' => (string)$r['period'],
            'subject_type' => (string)$r['subject_type'],
            'subject_id' => (string)$r['subject_id'],
            'subject_name' => ProfitP0Caliber::SUBJECT_TEXT[(string)$r['subject_type']] ?? '',
            'mer_id' => (int)$r['mer_id'],
            'order_ref' => (int)$r['order_ref'],
            'dispute_type' => (string)$r['dispute_type'],
            'dispute_type_text' => ProfitP0Caliber::text(ProfitP0Caliber::DISPUTE_TYPE_TEXT, $r['dispute_type']),
            'amount_disputed_cents' => ProfitP0Caliber::cents($r['amount_disputed']),
            'content' => (string)$r['content'],
            'status' => (int)$r['status'],
            'status_text' => ProfitP0Caliber::text(ProfitP0Caliber::DISPUTE_STATUS_TEXT, $r['status']),
            'deadline_at' => $deadline,
            'expired' => ($deadline !== null && $deadline !== '' && $now > $deadline),
            'decision' => (string)($r['decision'] ?? ''),
            'decision_amount_cents' => ProfitP0Caliber::cents($r['decision_amount'] ?? 0),
            'decision_remark' => (string)($r['decision_remark'] ?? ''),
            'decided_at' => $r['decided_at'] ?? null,
            'adjust_id' => (int)($r['adjust_id'] ?? 0),
            'create_time' => $r['create_time'] ?? null,
        ];
    }

    public function changeCard(array $r): array
    {
        return [
            'change_id' => (int)$r['change_id'],
            'change_no' => (string)$r['change_no'],
            'change_type' => (string)$r['type'],
            'change_type_text' => ['rate' => '调比例', 'line_create' => '新增合作线', 'line_update' => '修改合作线', 'line_delete' => '删除合作线'][(string)$r['type']] ?? '',
            'status' => (int)$r['status'],
            'status_text' => [0 => '草稿', 1 => '待审', 2 => '已通过', 3 => '已驳回', 4 => '已撤销'][(int)$r['status']] ?? '',
            'effective_mode' => (string)($r['effective_mode'] ?? 'immediate'),
            'created_at' => $r['created_at'] ?? null,
            'expire_at' => isset($r['created_at']) && $r['created_at']
                ? date('Y-m-d H:i:s', strtotime((string)$r['created_at']) + 7 * 86400) : null,
            'reason' => (string)($r['reason'] ?? ''),
        ];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function size(int $size): int
    {
        return max(1, min(100, $size));
    }

    private function sortOf(array $f, array $white, string $default): array
    {
        $sort = (string)($f['sort'] ?? $default);
        if (!in_array($sort, $white, true)) $sort = $default;
        $dir = strtolower((string)($f['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        return [$sort, $dir];
    }

    private function degradedOf(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') return [];
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static function ($x) {
            return $x !== '';
        }));
    }

    private function jsonOf($raw): array
    {
        if (is_array($raw)) return $raw;
        $s = trim((string)$raw);
        if ($s === '') return [];
        $d = json_decode($s, true);
        return is_array($d) ? $d : [];
    }
}
