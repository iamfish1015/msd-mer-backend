<?php
// +----------------------------------------------------------------------
// | 每食达 分润 P0 · T3：平台端运维服务（扎账锁 / 调整项 / 争议单）
// +----------------------------------------------------------------------
// | 权限：路由 option['_perm'] 已判（lock/dispute 走红线码 profit.settle.audit，仅超管）；
// |       本层再做一次 fail-closed 超管硬校验（双保险，与 v6/Profit.php 的 changeDecide 同风格）。
// | 写表边界：不写 profit_bill / profit_bill_item（T2 独占），只写 lock / adjust / dispute。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\repositories\meishida\ProfitP0OpsRepository;
use app\common\repositories\meishida\ProfitP0QueryRepository;

class V6ProfitP0OpsService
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

    // ==================================================================
    // 扎账锁
    // ==================================================================

    public function lockList(array $in): array
    {
        $year = trim((string)($in['year'] ?? ''));
        if ($year !== '' && !preg_match('/^\d{4}$/', $year)) {
            throw ProfitP0Caliber::err('PARAM_INVALID', 'year 必须是四位数年份', 400, 'year');
        }
        $list = $this->repo->lockList($year);
        $next = date('Y-m-01');
        $currentPeriod = date('Y-m', strtotime($next . ' -1 month'));
        $current = $this->repo->lockRow($currentPeriod);
        return $this->ok([
            'list' => $list,
            'total' => count($list),
            'year' => $year,
            'current_period' => $currentPeriod,
            'current_lock' => $current,
            'lock_rule' => [
                'lock_at' => $currentPeriod !== '' ? ProfitP0Caliber::lockAtOf($currentPeriod) : '',
                'notice_at' => 'T-7 通知',
                'preview_at' => 'T-5 预生成',
                'freeze_change_at' => 'T-3 比例变更冻结',
                'double_review' => '解锁必须双人复核：checker_admin_id 不得与操作人相同',
                'annual_final' => '年度封账（12 月期次年锁）永久不可解锁',
            ],
            'caliber' => ProfitP0Caliber::block(),
        ]);
    }

    public function lockApply(array $in, array $ctx): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        if ($period === '') {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 period', 400, 'period');
        }
        $res = $this->ops->applyLock(
            $period,
            (int)($ctx['operator_id'] ?? 0),
            (string)($in['remark'] ?? ''),
            \app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit')
        );
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    public function lockUnlock(array $in, array $ctx): array
    {
        if (!\app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit')) {
            throw ProfitP0Caliber::err('PERM_DENIED', '解锁需权限「提现/打款审核」（profit.settle.audit）', 403, '', ['missing' => 'profit.settle.audit']);
        }
        $lockId = (int)($in['lock_id'] ?? 0);
        if ($lockId <= 0) {
            throw ProfitP0Caliber::err('PARAM_INVALID', '缺少 lock_id', 400, 'lock_id');
        }
        $res = $this->ops->unlock(
            $lockId,
            (int)($ctx['operator_id'] ?? 0),
            (int)($in['checker_admin_id'] ?? 0),
            (string)($in['reason'] ?? ''),
            (string)($ctx['ip'] ?? '')
        );
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    // ==================================================================
    // 调整项
    // ==================================================================

    public function adjustList(array $in, int $page, int $pageSize): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        $res = $this->repo->adjustPage([
            'period' => $period,
            'subject_type' => (string)($in['subject_type'] ?? ''),
            'mer_id' => (string)($in['mer_id'] ?? ''),
            'status' => (string)($in['status'] ?? ''),
            'adjust_type' => (string)($in['adjust_type'] ?? ''),
        ], $page, $pageSize);
        return $this->ok([
            'list' => $res['list'],
            'total' => $res['count'],
            'page' => $page,
            'pageSize' => $pageSize,
            'caliber' => ProfitP0Caliber::block(),
        ]);
    }

    public function adjustCreate(array $in, array $ctx): array
    {
        $res = $this->ops->createAdjust($in, (int)($ctx['operator_id'] ?? 0), (string)($ctx['request_id'] ?? ''), \app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.rule.edit'));
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    // ==================================================================
    // 争议单
    // ==================================================================

    public function disputeList(array $in, int $page, int $pageSize): array
    {
        $period = ProfitP0Caliber::assertPeriod((string)($in['period'] ?? ''));
        $res = $this->repo->disputePage([
            'period' => $period,
            'subject_type' => (string)($in['subject_type'] ?? ''),
            'status' => (string)($in['status'] ?? ''),
            'bill_id' => (string)($in['bill_id'] ?? ''),
        ], $page, $pageSize);
        $pending = 0;
        foreach ($res['list'] as $d) if ((int)$d['status'] === 0) $pending++;
        return $this->ok([
            'list' => $res['list'],
            'total' => $res['count'],
            'page' => $page,
            'pageSize' => $pageSize,
            'pending_count' => $pending,
            'caliber' => ProfitP0Caliber::block(),
        ]);
    }

    public function disputeDecide(array $in, array $ctx): array
    {
        $res = $this->ops->decideDispute($in, (int)($ctx['operator_id'] ?? 0), \app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit'));
        $res['note'] = '裁定已落 profit_adjust；账单重算（version_no+1 / version_hash 更新）由 T2 账单生成触发，T3 不直写账单表';
        $res['caliber'] = ProfitP0Caliber::block();
        return $this->ok($res);
    }

    // ==================================================================

    private function ok(array $data, array $degraded = []): array
    {
        return ['ok' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded)), 'degraded_detail' => []];
    }
}
