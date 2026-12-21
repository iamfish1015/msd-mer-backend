<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：职人 / 业务员端「我的分润账单」（只读本人）
// +----------------------------------------------------------------------
// | 主体由 user token（UserTokenMiddleware）决定，**不接受前端传 subject_id**：
// |   distributor（分销职人）→ profit_bill.subject_type=distributor & subject_id=uid
// |   staff（内部业务员）    → profit_bill.subject_type=staff & subject_id=staff_uid
// | 跨主体一律 404（不泄露存在性，与 03 §2.4 同口径）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\meishida\ProfitP0QueryRepository;

class V6ProfitP0SubjectService
{
    /** @var ProfitP0QueryRepository */
    private $repo;

    public function __construct(ProfitP0QueryRepository $repo)
    {
        $this->repo = $repo;
    }

    /** GET /api/meishida/profit-p0/my-bill/list?period=&page=&pageSize= */
    public function myBills(int $uid, array $in, int $page, int $pageSize): array
    {
        if ($uid <= 0) {
            throw ProfitP0Caliber::err('UNAUTHORIZED', '未登录或登录已过期', 401);
        }
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        $distributor = $this->repo->subjectBillPage('distributor', $uid, ['period' => $period], $page, $pageSize);
        $staff = $this->repo->subjectBillPage('staff', $uid, ['period' => $period], $page, $pageSize);

        $list = [];
        foreach ([(['identity' => '分销职人', 'identity_key' => 'distributor', 'res' => $distributor]),
                     (['identity' => '内部业务员', 'identity_key' => 'staff', 'res' => $staff])] as $one) {
            foreach ((array)$one['res']['list'] as $bill) {
                $bill['identity'] = $one['identity'];
                $bill['identity_key'] = $one['identity_key'];
                $bill['payout_mode'] = ($one['identity_key'] === 'staff') ? 2 : null;
                $bill['payout_mode_text'] = ($one['identity_key'] === 'staff') ? '平台代发' : null;
                $list[] = $bill;
            }
        }
        usort($list, static function ($a, $b) {
            return strcmp((string)$b['period'], (string)$a['period']);
        });
        $degraded = [];
        if (!$list) $degraded[] = 'bill_not_generated';
        return $this->ok([
            'uid' => $uid,
            'list' => $list,
            'total' => count($list),
            'page' => $page,
            'pageSize' => $pageSize,
            'period' => $period,
            'settle_status' => 'P0 只读展示；到账进度由结算单（T4）提供',
            'caliber' => ProfitP0Caliber::block(),
        ], $degraded);
    }

    /** GET /api/meishida/profit-p0/my-bill/detail?bill_id= */
    public function myBillDetail(int $uid, int $billId): array
    {
        if ($uid <= 0) {
            throw ProfitP0Caliber::err('UNAUTHORIZED', '未登录或登录已过期', 401);
        }
        if ($billId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 bill_id', 400, 'bill_id');
        }
        $res = $this->repo->billDetail($billId);
        $subjectType = (string)($res['bill']['subject_type'] ?? '');
        $subjectId = (string)($res['bill']['subject_id'] ?? '');
        if (!in_array($subjectType, ['distributor', 'staff'], true) || (int)$subjectId !== $uid) {
            throw ProfitP0Caliber::err('NOT_FOUND', '账单不存在', 404, 'bill_id', ['resource' => 'bill', 'id' => $billId]);
        }
        $res['bill']['identity'] = ($subjectType === 'staff') ? '内部业务员' : '分销职人';
        $res['bill']['payout_mode'] = ($subjectType === 'staff') ? 2 : null;
        $res['bill']['payout_mode_text'] = ($subjectType === 'staff') ? '平台代发' : null;
        $res['caliber'] = ProfitP0Caliber::block();
        $degraded = (array)($res['summary']['degraded'] ?? []);
        foreach ($res['items'] as $it) if (empty($it['rate_display'])) $degraded[] = 'rate_display_missing';
        return $this->ok($res, $degraded);
    }

    /** GET /api/meishida/profit-p0/my-bill/income?period=（汇总卡：本期应收/已结算/比例说明） */
    public function myIncome(int $uid, array $in): array
    {
        if ($uid <= 0) {
            throw ProfitP0Caliber::err('UNAUTHORIZED', '未登录或登录已过期', 401);
        }
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') $period = date('Y-m');
        $sum = ['distributor_cents' => 0, 'staff_cents' => 0, 'total_cents' => 0, 'bill_count' => 0];
        $degraded = [];
        foreach ($this->repo->billsOfPeriod($period) as $b) {
            $st = (string)$b['subject_type'];
            $sid = (string)$b['subject_id'];
            if ((int)$sid !== $uid) continue;
            if ($st === 'distributor') { $sum['distributor_cents'] += ProfitP0Caliber::cents($b['payable_amount']); $sum['bill_count']++; }
            if ($st === 'staff') { $sum['staff_cents'] += ProfitP0Caliber::cents($b['payable_amount']); $sum['bill_count']++; }
        }
        $sum['total_cents'] = $sum['distributor_cents'] + $sum['staff_cents'];
        if ($sum['bill_count'] === 0) $degraded[] = 'bill_not_generated';
        return $this->ok([
            'uid' => $uid,
            'period' => $period,
            'summary' => $sum,
            'caliber' => ProfitP0Caliber::block(),
        ], $degraded);
    }

    private function ok(array $data, array $degraded = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => []];
    }
}
