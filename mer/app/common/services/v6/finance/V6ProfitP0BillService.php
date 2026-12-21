<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：平台端账单服务（列表 / 详情 / 生成 / 导出 / 比例版本）
// +----------------------------------------------------------------------
// | 职责：权限已由中间件判完（route option['_perm']），本层只做参数校验 + 口径 + 信封数据；
// |       账单写入唯一入口是 T2 `ProfitBillDraftRepository::generate()`（本类只调用，不直写表）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\meishida\ProfitLineException;
use app\common\repositories\meishida\ProfitP0QueryRepository;

class V6ProfitP0BillService
{
    /** @var ProfitP0QueryRepository */
    private $repo;

    public function __construct(ProfitP0QueryRepository $repo)
    {
        $this->repo = $repo;
    }

    /** GET /v6/api/profit/p0/bill/list */
    public function billList(array $in, int $page, int $pageSize): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') $period = date('Y-m');
        $f = [
            'period' => $period,
            'subject_type' => (string)($in['subject_type'] ?? ''),
            'mer_id' => (string)($in['mer_id'] ?? ''),
            'status' => (string)($in['status'] ?? ''),
            'rate_version' => (string)($in['rate_version'] ?? ''),
            'keyword' => (string)($in['keyword'] ?? ''),
            'sort' => (string)($in['sort'] ?? ''),
            'order' => (string)($in['order'] ?? ''),
        ];
        $res = $this->repo->billPage($f, $page, $pageSize);

        // 本账期汇总（不受分页影响；对账中心顶部数字）
        $bills = $this->repo->billsOfPeriod($period, [
            'subject_type' => $f['subject_type'], 'mer_id' => $f['mer_id'],
        ]);
        $sum = ['bill_count' => 0, 'payable_cents' => 0, 'gross_cents' => 0, 'platform_fee_cents' => 0,
            'line_fee_cents' => 0, 'merchant_net_cents' => 0, 'rounding_cents' => 0, 'cost_total_cents' => 0];
        $degraded = [];
        $versions = [];
        foreach ($bills as $b) {
            $sum['bill_count']++;
            $sum['payable_cents'] += ProfitP0Caliber::cents($b['payable_amount']);
            $sum['gross_cents'] += ProfitP0Caliber::cents($b['gross_amount']);
            $sum['platform_fee_cents'] += ProfitP0Caliber::cents($b['platform_fee_amount']);
            $sum['line_fee_cents'] += ProfitP0Caliber::cents($b['line_fee_amount']);
            $sum['merchant_net_cents'] += ProfitP0Caliber::cents($b['merchant_net_amount']);
            $sum['rounding_cents'] += ProfitP0Caliber::cents($b['rounding_amount']);
            $sum['cost_total_cents'] += ProfitP0Caliber::cents($b['cost_supply_amount'])
                + ProfitP0Caliber::cents($b['cost_delivery_amount'])
                + ProfitP0Caliber::cents($b['cost_packing_amount']);
            foreach (array_filter(explode(',', (string)$b['degraded'])) as $d) $degraded[$d] = true;
            if ((int)$b['rate_version_min'] > 0) $versions[(int)$b['rate_version_min']] = true;
            if ((int)$b['rate_version_max'] > 0) $versions[(int)$b['rate_version_max']] = true;
        }
        $vers = array_keys($versions);
        sort($vers);
        $lock = $this->repo->lockRow($period);
        $disputes = $this->repo->disputePage(['period' => $period], 1, 1);

        return $this->ok([
            'list' => $res['list'],
            'total' => $res['count'],
            'page' => $page,
            'pageSize' => $pageSize,
            'period' => $period,
            'period_summary' => $sum,
            'rate_versions' => $vers,
            'lock' => $lock,
            'dispute_total' => (int)$disputes['count'],
            'caliber' => ProfitP0Caliber::block(),
        ], array_keys($degraded));
    }

    /** GET /v6/api/profit/bill/detail */
    public function billDetail(int $billId): array
    {
        if ($billId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 bill_id', 400, 'bill_id');
        }
        $res = $this->repo->billDetail($billId);
        $res['caliber'] = ProfitP0Caliber::block();
        $res['bills_url'] = '/platform/profit/p0/bills?period=' . ($res['bill']['period'] ?? '');
        $degraded = (array)($res['summary']['degraded'] ?? []);
        foreach ($res['items'] as $it) {
            if (empty($it['rate_display'])) $degraded[] = 'rate_display_missing';
        }
        return $this->ok($res, $degraded);
    }

    /** POST /v6/api/profit/bill/generate（幂等；只调 T2 仓储，不直写 bill 表） */
    public function billGenerate(array $in): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 period', 400, 'period');
        }
        $subjectType = (string)($in['subject_type'] ?? '');
        if ($subjectType !== '' && !isset(ProfitP0Caliber::SUBJECT_TEXT[$subjectType])) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'subject_type 不合法', 400, 'subject_type');
        }
        $dryRun = (string)($in['dry_run'] ?? '') === '1';
        $class = 'app\\common\\repositories\\meishida\\ProfitBillDraftRepository';
        if (!class_exists($class)) {
            // 部署顺序：T2 先上（01-接口与路由 §4 部署依赖）；未部署时明确告知，不假装成功
            throw ProfitP0Caliber::err('DEPENDENCY_UNAVAILABLE', '账单仓储（T2）未部署，暂不能生成账单', 503, 'period', [
                'dependency' => 'ProfitBillDraftRepository',
            ]);
        }
        /** @var \app\common\repositories\meishida\ProfitBillDraftRepository $repo */
        $repo = app()->make($class);
        $t0 = microtime(true);
        $res = $repo->generate($period, ['subject_type' => $subjectType, 'dry_run' => $dryRun]);
        $res['duration_ms'] = (int)round((microtime(true) - $t0) * 1000);
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res, (array)($res['degraded'] ?? []));
    }

    /**
     * GET /v6/api/profit/bill/export（CSV，UTF-8 BOM）
     * @return array{filename:string,content:string,rows:int}
     */
    public function billExport(array $in): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') $period = date('Y-m');
        $subjectType = (string)($in['subject_type'] ?? '');
        if ($subjectType !== '' && !isset(ProfitP0Caliber::SUBJECT_TEXT[$subjectType])) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'subject_type 不合法', 400, 'subject_type');
        }
        $bills = $this->repo->billsOfPeriod($period, ['subject_type' => $subjectType]);
        if (!$bills) {
            throw ProfitP0Caliber::err('STATE_CONFLICT', '该账期无账单可导出（草稿/未生成均不允许）', 409, 'period', [
                'period' => $period, 'action' => 'export',
            ]);
        }
        $header = ['账期', '账单号', '主体', '主体ID', '商户ID', '订单数', '成交额(元)', '毛利G(元)',
            '平台分润佣金(元)', '分销职人佣金(元)', '业务员提成(元)', '商户毛利(元)', '尾差(元)',
            '应付(元)', '状态', '比例版本(最小)', '比例版本(最大)', '跨版本', '封版哈希', '明细行',
            '订单号', '行主体', '行比例比例版本', '行rate_display', '行金额(元)', '行方向', '尾差行'];
        $lines = [$this->csvRow($header)];
        $rows = 0;
        foreach ($bills as $b) {
            $detail = $this->repo->billDetail((int)$b['bill_id']);
            $items = $detail['items'];
            if (!$items) {
                $lines[] = $this->csvRow($this->billCsvBase($detail['bill'], ['', '', '', '', '', '', 0]));
                $rows++;
                continue;
            }
            foreach ($items as $it) {
                $lines[] = $this->csvRow(array_merge(
                    $this->billCsvBase($detail['bill'], []),
                    [
                        (string)$it['order_id'],
                        (string)$it['subject_type'],
                        (string)$it['rate_version'],
                        (string)$it['rate_display'],
                        number_format($it['amount_cents'] / 100, 2, '.', ''),
                        (string)$it['direction'],
                        $it['is_rounding'] ? '1' : '0',
                    ]
                ));
                $rows++;
            }
        }
        $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
        return [
            'filename' => 'profit-bills-' . $period . ($subjectType !== '' ? '-' . $subjectType : '') . '.csv',
            'content' => $csv,
            'rows' => $rows,
        ];
    }

    /** POST /v6/api/profit/rate-version/list */
    public function rateVersionList(array $in, int $page, int $pageSize): array
    {
        $scopeType = (string)($in['scope_type'] ?? '');
        if ($scopeType !== '' && !in_array($scopeType, ['natural', 'line', 'staff', 'global'], true)) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'scope_type 不合法', 400, 'scope_type');
        }
        $merId = (int)($in['mer_id'] ?? 0);
        if ($scopeType === 'line' && $merId <= 0) {
            throw ProfitP0Caliber::err('MERCHANT_AMBIGUOUS', '按合作线查版本必须指定 mer_id', 400, 'mer_id', [
                'candidates' => [], 'hint' => '传 mer_id',
            ]);
        }
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        $res = $this->repo->rateVersionPage([
            'scope_type' => $scopeType,
            'mer_id' => $merId,
            'line_id' => (string)($in['line_id'] ?? ''),
            'period' => $period,
        ], $page, $pageSize);
        return $this->ok([
            'list' => $res['list'],
            'total' => $res['count'],
            'page' => $page,
            'pageSize' => $pageSize,
            'scope_type' => $scopeType,
            'caliber' => ProfitP0Caliber::block(),
        ]);
    }

    /** GET /v6/api/profit/rate-version/detail */
    public function rateVersionDetail(int $id): array
    {
        if ($id <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 rate_version_id', 400, 'rate_version_id');
        }
        $res = $this->repo->rateVersionDetail($id);
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function billCsvBase(array $bill, array $tail): array
    {
        $base = [
            (string)$bill['period'],
            (string)$bill['bill_no'],
            (string)$bill['subject_type'],
            (string)$bill['subject_id'],
            (string)$bill['mer_id'],
            (string)$bill['order_count'],
            number_format($bill['gmv_cents'] / 100, 2, '.', ''),
            number_format($bill['gross_cents'] / 100, 2, '.', ''),
            number_format($bill['platform_fee_cents'] / 100, 2, '.', ''),
            number_format($bill['distributor_fee_cents'] / 100, 2, '.', ''),
            number_format($bill['staff_fee_cents'] / 100, 2, '.', ''),
            number_format($bill['merchant_net_cents'] / 100, 2, '.', ''),
            number_format($bill['rounding_cents'] / 100, 2, '.', ''),
            number_format($bill['payable_cents'] / 100, 2, '.', ''),
            (string)$bill['status_text'],
            (string)$bill['rate_version_min'],
            (string)$bill['rate_version_max'],
            $bill['rate_version_mixed'] ? '1' : '0',
            (string)$bill['version_hash'],
            '',
        ];
        return array_merge($base, $tail);
    }

    private function csvRow(array $cells): string
    {
        $out = [];
        foreach ($cells as $c) {
            $s = str_replace('"', '""', (string)$c);
            if (strpbrk($s, ",\"\r\n") !== false) $s = '"' . $s . '"';
            $out[] = $s;
        }
        return implode(',', $out);
    }

    private function ok(array $data, array $degraded = [], array $degradedDetail = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => $degradedDetail];
    }
}
