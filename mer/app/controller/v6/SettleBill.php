<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「月度分润结算单」（SettleBill）
// |   GET  /v6/api/profit/settle-bill/list          列表（按月/商户/线/状态）
// |   GET  /v6/api/profit/settle-bill/detail        详情（明细 + 对账）
// |   GET  /v6/api/profit/settle-bill/recon         对账看板（差异标红）
// |   POST /v6/api/profit/settle-bill/generate      生成（默认上月；dry_run 预演）
// |   POST /v6/api/profit/settle-bill/confirm       确认（待确认 → 已确认）
// |   POST /v6/api/profit/settle-bill/mark-paid     标记已打款（红线：仅超管）
// |   POST /v6/api/profit/settle-bill/close         关闭（必填原因）
// +----------------------------------------------------------------------
// | 与既有 eb_meishida_settlement_batch 的关系：
// |   settlement_batch = 平台资金批次（周期一张单，不分商户/不分线，**本控制器不改它**）；
// |   settle_bill      = 商户结算单（商户 × 月 × 线，逐单挂快照，商户可据此申请提现）。
// | 权限码沿用既有：读 = profit.settle.view；生成/确认 = profit.settle.view；
// |   打款/关闭 = profit.settle.audit（红线，仅超管）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\SettleBillRepository;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class SettleBill extends BaseController
{
    /** @var SettleBillRepository */
    private $repo;

    public function __construct(App $app, SettleBillRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    /** GET /v6/api/profit/settle-bill/list */
    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $filters = [
            'period' => trim((string)$this->request->param('period', '')),
            'period_from' => trim((string)$this->request->param('period_from', '')),
            'period_to' => trim((string)$this->request->param('period_to', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'line_type' => (int)$this->request->param('line_type', 0),
            'status' => trim((string)$this->request->param('status', 'all')),
            'keyword' => trim((string)$this->request->param('keyword', '')),
        ];
        $res = $this->repo->bills($filters, ['merchant_scope' => false], $page, $pageSize);
        return $this->respond($res);
    }

    /** GET /v6/api/profit/settle-bill/detail?bill_id= */
    public function detail()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $res = $this->repo->billDetail((int)$this->request->param('bill_id', 0), ['merchant_scope' => false], $page, $pageSize);
        return $this->respond($res);
    }

    /** GET /v6/api/profit/settle-bill/recon?period=YYYY-MM */
    public function recon()
    {
        $res = $this->repo->recon(['period' => trim((string)$this->request->param('period', ''))]);
        return $this->respond($res);
    }

    /** POST /v6/api/profit/settle-bill/generate  {month?, dry_run?, remark?} */
    public function generate()
    {
        $res = $this->repo->generate([
            'month' => trim((string)$this->request->param('month', '')),
            'dry_run' => (int)$this->request->param('dry_run', 0) === 1,
            'remark' => trim((string)$this->request->param('remark', '')),
            'request_id' => trim((string)$this->request->param('request_id', '')),
        ], $this->ctx());
        return $this->respond($res);
    }

    /** POST /v6/api/profit/settle-bill/confirm  {bill_id, remark?} */
    public function confirm()
    {
        $res = $this->repo->confirm(
            (int)$this->request->param('bill_id', 0),
            $this->ctx(),
            trim((string)$this->request->param('remark', ''))
        );
        return $this->respond($res);
    }

    /** POST /v6/api/profit/settle-bill/mark-paid  {bill_id, remark?}（红线：仅超管） */
    public function markPaid()
    {
        $ctx = $this->ctx();
        if (empty($ctx['is_super'])) {
            return V6Support::permDenied('profit.settle.audit', '标记打款为红线操作，仅超管可执行');
        }
        $res = $this->repo->markPaid(
            (int)$this->request->param('bill_id', 0),
            $ctx,
            trim((string)$this->request->param('remark', ''))
        );
        return $this->respond($res);
    }

    /** POST /v6/api/profit/settle-bill/close  {bill_id, reason} */
    public function close()
    {
        $ctx = $this->ctx();
        if (empty($ctx['is_super'])) {
            return V6Support::permDenied('profit.settle.audit', '关闭结算单为红线操作，仅超管可执行');
        }
        $res = $this->repo->close(
            (int)$this->request->param('bill_id', 0),
            $ctx,
            trim((string)$this->request->param('reason', ''))
        );
        return $this->respond($res);
    }

    // ------------------------------------------------------------------

    private function ctx(): array
    {
        $admin = [];
        try {
            $admin = (array)$this->request->adminInfo();
        } catch (\Throwable $e) {
            $admin = [];
        }
        $isSuper = false;
        try {
            $isSuper = \app\common\services\v6\V6PlatformPermService::isSuper($admin);
        } catch (\Throwable $e) {
            $isSuper = false;
        }
        return [
            'admin' => $admin,
            'operator_id' => (int)($admin['admin_id'] ?? 0),
            'operator_type' => 'admin',
            'is_super' => $isSuper,
        ];
    }

    private function respond(array $res)
    {
        if (!empty($res['ok'])) {
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
                'degraded_detail' => (array)($res['degraded_detail'] ?? []),
            ]);
        }
        return V6Support::err((int)$res['http'], (string)$res['code'], (string)$res['msg'], (array)($res['data'] ?? []));
    }
}
