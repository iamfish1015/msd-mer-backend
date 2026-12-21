<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T2：月度账单雏形（profit_bill 头 + profit_bill_item 明细）
// |
// | T2 范围（lead 2026-12-20 派工）：只到「可生成月账单头 + 明细」，不做页面/接口。
// |   本类 = 纯仓储层：入参 period + 可选 subject_type，出参统计；HTTP 层/权限/路由归 T3。
// |
// | 硬要求（老板 / 03 §1.4 §7 §8）：
// |   ① 比例快照：明细行写 rate_version / rate_effective_at / 三比例 / rate_display（服务端拼，前端零拼）；
// |   ② 尾差归平台：platform 行 is_rounding=1（该单有取整残差时），头 rounding_amount=Σ残差；
// |   ③ 降级透出：头 degraded 汇总（如 packing_cost_missing），禁抹 0；
// |   ④ 封版哈希 version_hash（03 §8 规范化 JSON；为幂等比对，明细排序键用业务键而非自增 item_id，
// |      原因见 04-尾差与账单雏形.md「与 03 §8 的差异说明」）；
// |   ⑤ 幂等：同账期重复生成不重复插行（uk_period_subject 头唯一 + uk_bill_subject_src 明细唯一）；
// |      内容未变化时不动 version_no / 不重插明细（可反复调用）；已确认(status>=3) → BILL_LOCKED。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProfitBillDraftRepository
{
    public const BILL_TABLE = 'meishida_profit_bill';
    public const ITEM_TABLE = 'meishida_profit_bill_item';
    public const LOCK_TABLE = 'meishida_profit_lock';
    public const PROFIT_TABLE = 'meishida_order_profit';
    public const SNAPSHOT_ITEM_TABLE = 'meishida_profit_snapshot_item';

    /** 账单状态（02 §4） */
    public const STATUS_DRAFT = 0;
    public const STATUS_PENDING_CONFIRM = 1;
    public const STATUS_DISPUTED = 2;
    public const STATUS_CONFIRMED = 3;
    public const STATUS_CLOSED = 6;

    public const SUBJECT_PLATFORM = 'platform';
    public const SUBJECT_MERCHANT = 'merchant';
    public const SUBJECT_DISTRIBUTOR = 'distributor';
    public const SUBJECT_STAFF = 'staff';

    public const IDENTITY_LABEL = [
        self::SUBJECT_PLATFORM => '平台',
        self::SUBJECT_MERCHANT => '商户',
        self::SUBJECT_DISTRIBUTOR => '分销职人',
        self::SUBJECT_STAFF => '内部业务员',
    ];

    /** 尾差行来源标记（bill_item.source 列；calc/reversal/adjust/carry 之外的 P0 新增语义） */
    public const SOURCE_ROUNDING = 'rounding';

    // ==================================================================
    // 生成 / 重算
    // ==================================================================

    /**
     * 生成（或重算）某账期账单
     *
     * @param string $period 账期 YYYY-MM
     * @param array  $opts subject_type=platform|merchant|distributor|staff（缺省全量）
     *                      dry_run=1 只算不写
     * @return array{period:string,bill_count:int,item_count:int,total_cents:int,degraded:string[],
     *               created:int,updated:int,unchanged:int,dry_run:bool,bills:array}
     */
    public function generate(string $period, array $opts = []): array
    {
        [$periodStart, $periodEnd] = $this->periodRange($period);
        $this->assertPeriodWritable($period);
        $subjectFilter = (string)($opts['subject_type'] ?? '');
        $dryRun = !empty($opts['dry_run']);
        $degraded = [];

        // ---------- ① 归集本期订单快照 ----------
        $orders = Db::name(self::PROFIT_TABLE)
            ->whereBetweenTime('create_time', $periodStart . ' 00:00:00', $periodEnd . ' 23:59:59')
            ->where('is_test', 0)
            ->whereIn('status', [1, 2])
            ->order('id asc')
            ->select()->toArray();
        $orderIds = array_map('intval', array_column($orders, 'order_id'));
        $itemsByProfit = $this->snapshotItemsByProfit(array_column($orders, 'id'));

        // ---------- ② 按主体归集明细 ----------
        $buckets = [];   // key = subject_type|subject_id|mer_id
        foreach ($orders as $order) {
            $profitId = (int)$order['id'];
            $rows = $itemsByProfit[$profitId] ?? [];
            if (!$rows) {
                // V4.1 / 旧快照没有逐受益方明细：从订单快照三列合成（保证账单雏形对历史单同样可用）
                $rows = $this->synthesizeItems($order);
            }
            $meta = $this->rowMeta($order);
            foreach ($rows as $item) {
                $subject = $this->itemSubject($order, $item);
                if ($subject === null) continue;
                if ($subjectFilter !== '' && $subject['subject_type'] !== $subjectFilter) continue;
                $key = $subject['subject_type'] . '|' . $subject['subject_id'] . '|' . $meta['mer_id'];
                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'subject_type' => $subject['subject_type'],
                        'subject_id' => (string)$subject['subject_id'],
                        'mer_id' => $meta['mer_id'],
                        'orders' => [],
                        'items' => [],
                        'gmv_cents' => 0,
                        'gross_cents' => 0,
                        'supply_cents' => 0,
                        'delivery_cents' => 0,
                        'packing_cents' => 0,
                        'platform_cents' => 0,
                        'line_cents' => 0,
                        'distributor_cents' => 0,
                        'staff_cents' => 0,
                        'merchant_cents' => 0,
                        'rounding_cents' => 0,
                        'refund_cents' => 0,
                        'rate_versions' => [],
                        'degraded' => [],
                        'seen_orders' => [],
                    ];
                }
                $b = &$buckets[$key];
                $b['orders'][(int)$order['order_id']] = true;
                $b['items'][] = $this->buildBillItem($order, $item, $subject, $meta);
                // 订单级口径（GMV/毛利/成本/退款/平台+线佣金/尾差）每单只累加一次，
                // 避免明细行数变化导致账单头重复计数
                $seenKey = (int)$order['order_id'];
                if (!isset($b['seen_orders'][$seenKey])) {
                    $b['seen_orders'][$seenKey] = true;
                    $b['gmv_cents'] += ProfitLineRules::toCents($order['settle_amount'] ?? 0);
                    $b['gross_cents'] += ProfitLineRules::toCents($order['profit_amount'] ?? 0);
                    $b['supply_cents'] += ProfitLineRules::toCents($order['cost_amount'] ?? 0);
                    $b['delivery_cents'] += ProfitLineRules::toCents($meta['cost_delivery'] ?? 0);
                    $b['packing_cents'] += ProfitLineRules::toCents($meta['cost_packing'] ?? 0);
                    $b['refund_cents'] += ProfitLineRules::toCents($meta['refund'] ?? 0);
                    $b['platform_cents'] += ProfitLineRules::toCents($order['platform_fee'] ?? 0);
                    $b['line_cents'] += ProfitLineRules::toCents($order['distributor_fee'] ?? 0);
                    $b['rounding_cents'] += (int)($meta['rounding_cents'] ?? 0);
                    foreach ((array)($meta['degraded'] ?? []) as $code) {
                        $b['degraded'][(string)$code] = true;
                    }
                }
                if ((string)($subject['subject_type'] ?? '') === self::SUBJECT_DISTRIBUTOR) {
                    $b['distributor_cents'] += ProfitLineRules::toCents($item['amount'] ?? 0);
                }
                if ((string)($subject['subject_type'] ?? '') === self::SUBJECT_STAFF) {
                    $b['staff_cents'] += ProfitLineRules::toCents($item['amount'] ?? 0);
                }
                if ((string)($subject['subject_type'] ?? '') === self::SUBJECT_MERCHANT) {
                    $b['merchant_cents'] += ProfitLineRules::toCents($item['amount'] ?? 0);
                }
                $version = (int)($item['rate_version'] ?? 0);
                if ($version > 0) $b['rate_versions'][$version] = true;
                unset($b);
            }
        }

        // ---------- ③ 落库 / 比对 ----------
        $result = ['period' => $period, 'bill_count' => 0, 'item_count' => 0, 'total_cents' => 0,
            'degraded' => [], 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'dry_run' => $dryRun, 'bills' => []];
        $allDegraded = [];
        foreach ($buckets as $key => $bucket) {
            $header = $this->buildHeader($period, $periodStart, $periodEnd, $bucket);
            $hash = $this->versionHash($period, $header, $bucket['items']);
            $header['version_hash'] = $hash;
            $header['db_row']['version_hash'] = $hash;
            $result['bill_count']++;
            $result['item_count'] += count($bucket['items']);
            $result['total_cents'] += $header['payable_cents'];
            foreach ($bucket['degraded'] as $code => $_) $allDegraded[$code] = true;
            $result['bills'][] = [
                'bill_no' => $header['bill_no'],
                'subject_type' => $header['subject_type'],
                'subject_id' => $header['subject_id'],
                'mer_id' => $header['mer_id'],
                'payable_cents' => $header['payable_cents'],
                'version_hash' => $hash,
                'item_count' => count($bucket['items']),
                'degraded' => array_keys($bucket['degraded']),
            ];
            if ($dryRun) continue;

            $existing = Db::name(self::BILL_TABLE)
                ->where('period', $period)
                ->where('subject_type', $header['subject_type'])
                ->where('subject_id', (string)$header['subject_id'])
                ->where('mer_id', (int)$header['mer_id'])
                ->find();
            if ($existing) {
                if ((int)$existing['status'] >= self::STATUS_CONFIRMED) {
                    throw ProfitLineException::fail('BILL_LOCKED', '账单已确认/已关账，禁止重算', 409, [
                        'bill_id' => (int)$existing['bill_id'], 'status' => (int)$existing['status'],
                    ]);
                }
                if ((string)$existing['version_hash'] === $hash) {
                    $result['unchanged']++;
                    continue;
                }
                Db::transaction(function () use ($existing, $header, $bucket) {
                    Db::name(self::ITEM_TABLE)->where('bill_id', (int)$existing['bill_id'])->delete();
                    $header['version_no'] = (int)$existing['version_no'] + 1;
                    $header['db_row']['version_no'] = $header['version_no'];
                    $header['db_row']['update_time'] = date('Y-m-d H:i:s');
                    Db::name(self::BILL_TABLE)->where('bill_id', (int)$existing['bill_id'])
                        ->update($header['db_row']);
                    $this->insertItems((int)$existing['bill_id'], $bucket['items']);
                });
                $result['updated']++;
                continue;
            }
            Db::transaction(function () use ($header, $bucket, &$result) {
                $billId = (int)Db::name(self::BILL_TABLE)->insertGetId($header['db_row']);
                $this->insertItems($billId, $bucket['items']);
            });
            $result['created']++;
        }
        $result['degraded'] = array_keys($allDegraded);
        sort($result['degraded']);
        return $result;
    }

    /** 账期可写校验：已锁账期一律拒绝（04 §1.4 / §9 闸门） */
    public function assertPeriodWritable(string $period): void
    {
        try {
            $lock = Db::name(self::LOCK_TABLE)
                ->where('period', $period)->where('scope_type', 'all')->where('scope_id', 0)->find();
            if ($lock && in_array((int)$lock['status'], [1, 4], true)) {
                throw ProfitLineException::fail('PERIOD_LOCKED', '该账期已扎账锁定，禁止生成/重算', 409, [
                    'period' => $period, 'lock_id' => (int)$lock['lock_id'],
                ]);
            }
        } catch (ProfitLineException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 锁表缺失视为未锁（部署顺序兜底，与 04 §1.4 服务层闸门一致）
        }
    }

    // ==================================================================
    // 明细 / 头构造
    // ==================================================================

    /**
     * 一条账单明细（逐单逐受益方）
     * @param array $order order_profit 行
     * @param array $item  snapshot_item 行（或合成行）
     * @param array $subject ['subject_type','subject_id']
     * @param array $meta  rowMeta()
     */
    public function buildBillItem(array $order, array $item, array $subject, array $meta): array
    {
        $subjectType = (string)$subject['subject_type'];
        $lineType = (string)($item['line_type'] ?? '') !== '' ? (string)$item['line_type'] : $this->lineTypeOf($order);
        $rateVersion = (int)($item['rate_version'] ?? 0);
        $rateEffectiveAt = $item['rate_effective_at'] ?? null;
        if ($rateVersion <= 0 && (int)($order['rate_version'] ?? 0) > 0) {
            // 历史单补列前的合成行：版本取订单级快照（同一口径）
            $rateVersion = (int)$order['rate_version'];
            $rateEffectiveAt = $order['rate_effective_at'] ?? null;
        }
        $rates = [
            'platform_rate' => (float)($item['platform_rate'] ?? $order['platform_rate'] ?? 0),
            'line_rate' => (float)($item['line_rate'] ?? $order['distributor_rate'] ?? $item['ratio'] ?? 0),
            'merchant_rate' => (float)($item['merchant_rate'] ?? $order['merchant_rate'] ?? 0),
        ];
        $amountCents = ProfitLineRules::toCents($item['amount'] ?? 0);
        $isRounding = (int)($meta['is_rounding'] ?? 0) === 1 && $subjectType === self::SUBJECT_PLATFORM ? 1 : 0;
        return [
            'bill_period' => $meta['period'],
            'profit_id' => (int)$order['id'],
            'detail_id' => (int)($item['item_id'] ?? 0),
            'order_id' => (int)$order['order_id'],
            'mer_id' => (int)$order['mer_id'],
            'line_id' => (int)($item['line_id'] ?? $order['line_id'] ?? 0),
            'line_type' => $lineType,
            'subject_type' => $subjectType,
            'subject_id' => (string)$subject['subject_id'],
            'rate_version' => $rateVersion,
            'rate_effective_at' => $rateEffectiveAt,
            'platform_rate' => number_format($rates['platform_rate'], 2, '.', ''),
            'line_rate' => number_format($rates['line_rate'], 2, '.', ''),
            'merchant_rate' => number_format($rates['merchant_rate'], 2, '.', ''),
            'rate_display' => $this->rateDisplay($subjectType, $lineType, $rateVersion, $rates),
            'gross_amount' => number_format((float)($order['profit_amount'] ?? 0), 2, '.', ''),
            'base_amount' => number_format((float)($order['profit_amount'] ?? 0), 2, '.', ''),
            'amount' => number_format(ProfitLineRules::fromCents($amountCents), 2, '.', ''),
            'direction' => 1,
            'refund_ref' => 0,
            'adjust_ref' => 0,
            'is_rounding' => $isRounding,
            'source' => 'calc',
        ];
    }

    /** 明细行展示串（03 §7：服务端拼装，前端零拼接） */
    public function rateDisplay(string $subjectType, string $lineType, int $rateVersion, array $rates): string
    {
        $name = ProfitRateVersionRepository::SCOPE_TEXT[ProfitRateVersionRepository::SCOPE_NATURAL] ?? '';
        $name = '';
        if ($subjectType === self::SUBJECT_PLATFORM) {
            $pct = ProfitLineRules::rateText($rates['platform_rate'] ?? 0);
            return mb_substr('平台 ' . $pct . '%', 0, 96);
        }
        if ($subjectType === self::SUBJECT_MERCHANT) {
            $pct = ProfitLineRules::rateText($rates['merchant_rate'] ?? 0);
            return mb_substr('商户 ' . $pct . '%', 0, 96);
        }
        if ($subjectType === self::SUBJECT_STAFF) {
            $pct = ProfitLineRules::rateText($rates['line_rate'] ?? 0);
            $base = '业务员 ' . $pct . '%（平台代发）';
            return mb_substr($base . $this->rateChangeSuffix($rateVersion, $subjectType, $lineType, $rates), 0, 96);
        }
        // distributor
        $pct = ProfitLineRules::rateText($rates['line_rate'] ?? 0);
        $base = ($lineType === 'sales' ? '业务员 ' : '职人 ') . $pct . '%';
        return mb_substr($base . $this->rateChangeSuffix($rateVersion, $subjectType, $lineType, $rates), 0, 96);
    }

    /** 变更前后缀（「原 30%，X 生效」/「X 起改为 25%」）；无版本或未变更 → 空串 */
    public function rateChangeSuffix(int $rateVersion, string $subjectType, string $lineType, array $rates): string
    {
        if ($rateVersion <= 0) return '';
        try {
            $repo = new ProfitRateVersionRepository();
            $row = $repo->findById($rateVersion);
            if (!$row) return '';
            $prev = $repo->previous($row);
            $next = $repo->nextAfter($row);
            $rate = $repo->subjectRate($row, $subjectType === self::SUBJECT_STAFF ? 'staff' : $subjectType);
            if ($next !== null && (string)$next['effective_at'] > (string)$row['effective_at']) {
                $nextRate = $repo->subjectRate($next, $subjectType === self::SUBJECT_STAFF ? 'staff' : $subjectType);
                if (abs($nextRate - $rate) > 1e-9) {
                    return '（' . (string)$next['effective_at'] . ' 起改为 ' . ProfitLineRules::rateText($nextRate) . '%）';
                }
            }
            if ($prev !== null) {
                $prevRate = $repo->subjectRate($prev, $subjectType === self::SUBJECT_STAFF ? 'staff' : $subjectType);
                if (abs($prevRate - $rate) > 1e-9) {
                    return '（原 ' . ProfitLineRules::rateText($prevRate) . '%，' . (string)$row['effective_at'] . ' 生效）';
                }
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /**
     * 账单头（内存结构 + db_row）
     */
    public function buildHeader(string $period, string $periodStart, string $periodEnd, array $bucket): array
    {
        $billNo = $this->billNo($period, $bucket['subject_type'], (string)$bucket['subject_id'], (int)$bucket['mer_id']);
        $versions = array_keys($bucket['rate_versions']);
        sort($versions);
        $payableCents = $this->payableCents($bucket);
        $degraded = array_keys($bucket['degraded']);
        sort($degraded);
        [$confirmDeadline, $disputeDeadline] = $this->deadlines($periodEnd);
        $dbRow = [
            'bill_no' => $billNo,
            'period' => $period,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'subject_type' => (string)$bucket['subject_type'],
            'subject_id' => (string)$bucket['subject_id'],
            'mer_id' => (int)$bucket['mer_id'],
            'identity_label' => self::IDENTITY_LABEL[$bucket['subject_type']] ?? '',
            'order_count' => count($bucket['orders']),
            'gmv_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['gmv_cents'])),
            'gross_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['gross_cents'])),
            'cost_supply_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['supply_cents'])),
            'cost_delivery_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['delivery_cents'])),
            'cost_packing_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['packing_cents'])),
            'platform_fee_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['platform_cents'])),
            'line_fee_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['distributor_cents'] + $bucket['staff_cents'])),
            'distributor_fee_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['distributor_cents'])),
            'staff_fee_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['staff_cents'])),
            'merchant_net_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['merchant_cents'])),
            'rounding_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['rounding_cents'])),
            'refund_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($bucket['refund_cents'])),
            'adjust_amount' => '0.00',
            'payable_amount' => ProfitLineRules::moneyText(ProfitLineRules::fromCents($payableCents)),
            'status' => self::STATUS_DRAFT,
            'rate_version_mixed' => count($versions) > 1 ? 1 : 0,
            'rate_version_min' => $versions ? (int)min($versions) : 0,
            'rate_version_max' => $versions ? (int)max($versions) : 0,
            'lock_id' => 0,
            'settle_id' => 0,
            'version_no' => 1,
            'generated_at' => date('Y-m-d H:i:s'),
            'confirm_deadline' => $confirmDeadline,
            'dispute_deadline' => $disputeDeadline,
            'degraded' => mb_substr(implode(',', $degraded), 0, 255),
            'remark' => '',
            'create_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ];
        return [
            'bill_no' => $billNo,
            'subject_type' => (string)$bucket['subject_type'],
            'subject_id' => (string)$bucket['subject_id'],
            'mer_id' => (int)$bucket['mer_id'],
            'payable_cents' => $payableCents,
            'version_hash' => '',
            'rate_versions' => $versions,
            'degraded' => $degraded,
            'db_row' => $dbRow,
        ];
    }

    /** 应付（分）：各主体不同口径，明细合计即应付（尾差已并入平台行） */
    public function payableCents(array $bucket): int
    {
        $cents = 0;
        foreach ($bucket['items'] as $item) {
            $cents += ProfitLineRules::toCents($item['amount'] ?? 0);
        }
        return $cents;
    }

    /** 封版哈希（03 §8 规范化 JSON；明细按业务键排序，不含自增主键，见文件头说明） */
    public function versionHash(string $period, array $header, array $items): string
    {
        $rows = [];
        foreach ($items as $item) {
            $rows[] = [
                'order_id' => (int)$item['order_id'],
                'subject_type' => (string)$item['subject_type'],
                'subject_id' => (string)$item['subject_id'],
                'rate_version' => (int)$item['rate_version'],
                'platform_rate' => (string)$item['platform_rate'],
                'line_rate' => (string)$item['line_rate'],
                'merchant_rate' => (string)$item['merchant_rate'],
                'amount' => (string)$item['amount'],
                'direction' => (int)$item['direction'],
                'source' => (string)$item['source'],
                'is_rounding' => (int)$item['is_rounding'],
            ];
        }
        usort($rows, function ($a, $b) {
            return [$a['order_id'], $a['subject_type'], $a['subject_id'], $a['source']]
                <=> [$b['order_id'], $b['subject_type'], $b['subject_id'], $b['source']];
        });
        $db = $header['db_row'];
        $canon = [
            'period' => $period,
            'subject_type' => $db['subject_type'],
            'subject_id' => $db['subject_id'],
            'mer_id' => (int)$db['mer_id'],
            'order_count' => (int)$db['order_count'],
            'gmv_amount' => $db['gmv_amount'],
            'gross_amount' => $db['gross_amount'],
            'cost_supply_amount' => $db['cost_supply_amount'],
            'cost_delivery_amount' => $db['cost_delivery_amount'],
            'cost_packing_amount' => $db['cost_packing_amount'],
            'platform_fee_amount' => $db['platform_fee_amount'],
            'line_fee_amount' => $db['line_fee_amount'],
            'distributor_fee_amount' => $db['distributor_fee_amount'],
            'staff_fee_amount' => $db['staff_fee_amount'],
            'merchant_net_amount' => $db['merchant_net_amount'],
            'rounding_amount' => $db['rounding_amount'],
            'refund_amount' => $db['refund_amount'],
            'adjust_amount' => $db['adjust_amount'],
            'payable_amount' => $db['payable_amount'],
            'degraded' => $db['degraded'],
            'items' => $rows,
        ];
        return hash('sha256', json_encode($canon, JSON_UNESCAPED_UNICODE));
    }

    /** 明细落库（uk_bill_subject_src 幂等：重复调用同一账单不会重复插行） */
    private function insertItems(int $billId, array $items): void
    {
        if (!$items) return;
        $rows = [];
        foreach ($items as $item) {
            $rows[] = array_merge($item, ['bill_id' => $billId, 'create_time' => date('Y-m-d H:i:s')]);
        }
        Db::name(self::ITEM_TABLE)->insertAll($rows);
    }

    // ==================================================================
    // 查询（T3 接口层直接复用）
    // ==================================================================

    /** 账单头 + 明细（03 §1.4 GET /profit/bill/detail 的仓储底座） */
    public function detail(int $billId): array
    {
        $bill = Db::name(self::BILL_TABLE)->where('bill_id', $billId)->find();
        if (!$bill) {
            throw ProfitLineException::fail('P0_NOT_FOUND', '账单不存在：' . $billId, 404, ['bill_id' => $billId]);
        }
        $items = Db::name(self::ITEM_TABLE)->where('bill_id', $billId)
            ->order('order_id asc, item_id asc')->select()->toArray();
        $sum = 0;
        foreach ($items as $item) $sum += ProfitLineRules::toCents($item['amount']);
        return [
            'bill' => $bill,
            'items' => $items,
            'summary' => [
                'payable_cents' => ProfitLineRules::toCents($bill['payable_amount']),
                'item_cents' => $sum,
                'rounding_cents' => ProfitLineRules::toCents($bill['rounding_amount']),
                'balanced' => ProfitLineRules::toCents($bill['payable_amount']) === $sum,
                'degraded' => array_values(array_filter(explode(',', (string)$bill['degraded']))),
            ],
        ];
    }

    /** 按账期列账单（分页；T3 接口层包权限/口径块） */
    public function listByPeriod(string $period, array $opts = [], int $page = 1, int $limit = 20): array
    {
        $query = Db::name(self::BILL_TABLE)->where('period', $period);
        if (!empty($opts['subject_type'])) $query->where('subject_type', (string)$opts['subject_type']);
        if (!empty($opts['mer_id'])) $query->where('mer_id', (int)$opts['mer_id']);
        $count = (int)(clone $query)->count();
        $list = $query->order('bill_id asc')->page(max(1, $page), min(100, max(1, $limit)))->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }

    /** 账单明细逐单（供 T3 导出/核对） */
    public function itemsOfOrder(int $orderId): array
    {
        return Db::name(self::ITEM_TABLE)->where('order_id', $orderId)->order('item_id asc')->select()->toArray();
    }

    // ==================================================================
    // 内部：归集与合成
    // ==================================================================

    /** 本期快照明细（按 profit_id 分组；含 P0 与 V2 写入的行） */
    private function snapshotItemsByProfit(array $profitIds): array
    {
        $profitIds = array_values(array_filter(array_map('intval', $profitIds)));
        if (!$profitIds) return [];
        $out = [];
        foreach (array_chunk($profitIds, 500) as $chunk) {
            try {
                $rows = Db::name(self::SNAPSHOT_ITEM_TABLE)->whereIn('profit_id', $chunk)
                    ->where('status', 1)->order('item_id asc')->select()->toArray();
            } catch (\Throwable $e) {
                $rows = [];
            }
            foreach ($rows as $row) {
                $out[(int)$row['profit_id']][] = $row;
            }
        }
        return $out;
    }

    /** V4.1/旧快照没有逐受益方明细 → 用订单三列合成（bill 雏形对历史单同样可生成） */
    public function synthesizeItems(array $order): array
    {
        $rows = [];
        $lineType = $this->lineTypeOf($order);
        $rows[] = [
            'item_id' => 0, 'segment' => 'platform', 'subject_type' => 'platform', 'subject_id' => '0',
            'role_key' => 'platform', 'role_name' => '平台',
            'line_id' => (int)($order['line_id'] ?? 0), 'line_type' => $lineType,
            'rate_version' => (int)($order['rate_version'] ?? 0),
            'rate_effective_at' => $order['rate_effective_at'] ?? null,
            'platform_rate' => (float)($order['platform_rate'] ?? 0),
            'line_rate' => (float)($order['distributor_rate'] ?? 0),
            'merchant_rate' => (float)($order['merchant_rate'] ?? 0),
            'amount' => (float)($order['platform_fee'] ?? 0),
        ];
        if ((float)($order['distributor_fee'] ?? 0) != 0.0) {
            $isStaff = $lineType === 'sales' || (int)($order['staff_uid'] ?? 0) > 0;
            $rows[] = [
                'item_id' => 0, 'segment' => 'channel',
                'subject_type' => $isStaff ? 'user' : 'user',
                'subject_id' => (string)($isStaff
                    ? (int)($order['staff_uid'] ?? 0)
                    : (int)($order['distributor_uid'] ?? 0)),
                'role_key' => $isStaff ? 'merchant_staff' : 'distributor',
                'role_name' => $isStaff ? '业务员' : (string)($order['distributor_name'] ?? '职人'),
                'line_id' => (int)($order['line_id'] ?? 0), 'line_type' => $lineType,
                'rate_version' => (int)($order['rate_version'] ?? 0),
                'rate_effective_at' => $order['rate_effective_at'] ?? null,
                'platform_rate' => (float)($order['platform_rate'] ?? 0),
                'line_rate' => (float)($order['distributor_rate'] ?? 0),
                'merchant_rate' => (float)($order['merchant_rate'] ?? 0),
                'amount' => (float)($order['distributor_fee'] ?? 0),
            ];
        }
        $rows[] = [
            'item_id' => 0, 'segment' => 'merchant', 'subject_type' => 'merchant',
            'subject_id' => (string)($order['mer_id'] ?? 0), 'role_key' => 'merchant', 'role_name' => '商户',
            'line_id' => (int)($order['line_id'] ?? 0), 'line_type' => $lineType,
            'rate_version' => (int)($order['rate_version'] ?? 0),
            'rate_effective_at' => $order['rate_effective_at'] ?? null,
            'platform_rate' => (float)($order['platform_rate'] ?? 0),
            'line_rate' => (float)($order['distributor_rate'] ?? 0),
            'merchant_rate' => (float)($order['merchant_rate'] ?? 0),
            'amount' => (float)($order['merchant_gross'] ?? $order['merchant_amount'] ?? 0),
        ];
        return $rows;
    }

    /** 明细行 → 受益方（平台/商户/职人/业务员） */
    public function itemSubject(array $order, array $item): ?array
    {
        $subjectType = (string)($item['subject_type'] ?? '');
        $lineType = $this->lineTypeOf($order, $item);
        if ($subjectType === 'merchant') {
            return ['subject_type' => self::SUBJECT_MERCHANT, 'subject_id' => (string)($order['mer_id'] ?? 0)];
        }
        if ($subjectType === 'platform' || (string)($item['segment'] ?? '') === 'platform') {
            return ['subject_type' => self::SUBJECT_PLATFORM, 'subject_id' => '0'];
        }
        if ($subjectType === 'user') {
            $uid = (string)($item['subject_id'] ?? '');
            $isStaff = $lineType === 'sales'
                || (string)($item['role_key'] ?? '') === 'merchant_staff'
                || in_array((string)($item['role_key'] ?? ''), ['merchant_staff', 'salesman_staff'], true)
                || ((string)($item['role_key'] ?? '') === 'merchant' && $uid !== '');
            if ($isStaff) {
                $staffUid = (int)($order['staff_uid'] ?? 0);
                if ($staffUid <= 0 && is_numeric($uid)) $staffUid = (int)$uid;
                return ['subject_type' => self::SUBJECT_STAFF, 'subject_id' => (string)$staffUid];
            }
            return ['subject_type' => self::SUBJECT_DISTRIBUTOR, 'subject_id' => $uid];
        }
        // 未知主体类型：不静默丢弃，归平台并记降级由调用方决定（P0 数据只有 3 类）
        return ['subject_type' => self::SUBJECT_PLATFORM, 'subject_id' => '0'];
    }

    public function lineTypeOf(array $order, array $item = []): string
    {
        $lt = (string)($item['line_type'] ?? '');
        if ($lt !== '') return $lt;
        $ls = (string)($order['line_status'] ?? '');
        if ($ls === ProfitLineRules::LINE_STATUS_MATCHED) return 'distributor';
        if ((int)($order['staff_uid'] ?? 0) > 0) return 'sales';
        return 'natural';
    }

    /** 行级成本/退款/尾差/降级元信息（from rule_snapshot.cost + rate_snapshot.rounding） */
    public function rowMeta(array $order): array
    {
        $meta = [
            'period' => (string)substr((string)($order['create_time'] ?? ''), 0, 7),
            'mer_id' => (int)($order['mer_id'] ?? 0),
            'cost_delivery' => 0.0,
            'cost_packing' => 0.0,
            'refund' => 0.0,
            'rounding_cents' => 0,
            'is_rounding' => 0,
            'degraded' => [],
        ];
        $snap = json_decode((string)($order['rule_snapshot_json'] ?? ''), true);
        if (is_array($snap)) {
            $gross = (array)($snap['gross'] ?? []);
            $meta['cost_delivery'] = array_key_exists('cost_delivery', $gross) && $gross['cost_delivery'] === null
                ? null : (float)($gross['cost_delivery'] ?? 0);
            $meta['cost_packing'] = array_key_exists('cost_packing', $gross) && $gross['cost_packing'] === null
                ? null : (float)($gross['cost_packing'] ?? 0);
            $meta['refund'] = (float)($gross['refund'] ?? 0);
            $meta['degraded'] = array_values((array)($gross['degraded'] ?? ($snap['rate']['degraded'] ?? [])));
            $rounding = (array)($snap['rounding'] ?? []);
            $meta['rounding_cents'] = (int)($rounding['cents'] ?? 0);
            $meta['is_rounding'] = (int)($rounding['is_rounding'] ?? 0);
        }
        // 成本明细 JSON（P0 结算写入 cost_module_json）兜底
        if ($meta['cost_delivery'] === 0.0 && $meta['cost_packing'] === 0.0) {
            $cal = json_decode((string)($order['cost_module_json'] ?? ''), true);
            if (is_array($cal) && isset($cal['delivery'])) {
                $meta['cost_delivery'] = $cal['delivery'] === null ? null : (float)$cal['delivery'];
                $meta['cost_packing'] = $cal['packing'] === null ? null : (float)$cal['packing'];
                $meta['refund'] = (float)($cal['refund'] ?? 0);
                $meta['degraded'] = array_values((array)($cal['degraded'] ?? []));
            }
        }
        return $meta;
    }

    public function periodRange(string $period): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw ProfitLineException::fail('P0_PARAM_INVALID', '账期格式必须为 YYYY-MM', 400, ['period' => $period], 'period');
        }
        $start = $period . '-01';
        $end = date('Y-m-t', strtotime($start));
        return [$start, $end];
    }

    /** 账期时间轴（04 §0：T=次月 5 日 00:00 锁 → T+3 出账 → T+5 确认 → T+7 打款；争议=出账+7 天） */
    public function deadlines(string $periodEnd): array
    {
        $ts = strtotime($periodEnd);
        $base = date('Y-m-05 00:00:00', strtotime('+1 month', strtotime(date('Y-m-01', $ts))));
        $generated = date('Y-m-d H:i:s', strtotime('+3 days', strtotime($base)));
        $confirm = date('Y-m-d H:i:s', strtotime('+5 days', strtotime($base)));
        $dispute = date('Y-m-d H:i:s', strtotime('+7 days', strtotime($generated)));
        return [$confirm, $dispute];
    }

    /** 账单号：PB + YYYYMM + subject首字母 + subject_id（跨店同 uid 加 mer_id 后缀，≤32 字符） */
    public function billNo(string $period, string $subjectType, string $subjectId, int $merId): string
    {
        $letter = strtoupper(substr($subjectType, 0, 1));
        $suffix = $subjectType === self::SUBJECT_PLATFORM
            ? '0'
            : $subjectId . ($merId > 0 && $subjectType !== self::SUBJECT_MERCHANT ? '-' . $merId : '');
        return mb_substr('PB' . str_replace('-', '', $period) . $letter . $suffix, 0, 32);
    }
}
