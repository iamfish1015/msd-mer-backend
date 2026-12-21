<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「我的结算单」
// |   GET  /m6/api/profit/settle-bill/list          我的结算单（按线筛选/两个 Tab）
// |   GET  /m6/api/profit/settle-bill/detail        结算单详情（明细 + 对账；只读本店）
// |   GET  /m6/api/profit/settle-bill/withdrawable  可提现额度（结算单口径）
// |   POST /m6/api/profit/settle-bill/withdraw-apply 从结算单金额申请提现
// +----------------------------------------------------------------------
// | 隔离：mer_id 只取会话；单据跨店一律 404（不泄漏存在性）。
// | 提现：最终仍调用既有 V6MerchantFinanceService::withdrawApply（余额/手续费/审核/审计不变），
// |       本控制器只多加一道「不得超过已确认结算单可提现额度」的来源校验，并落关联行。
// | 权限：读 = profit.bill.view；提现 = withdraw.view（既有红线码，仅店主）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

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

    /** GET /m6/api/profit/settle-bill/list?period=&line_type=&status=&page=&pageSize= */
    public function lst()
    {
        [$merId] = $this->scope();
        if ($merId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $filters = [
            'period' => trim((string)$this->request->param('period', '')),
            'period_from' => trim((string)$this->request->param('period_from', '')),
            'period_to' => trim((string)$this->request->param('period_to', '')),
            'line_type' => (int)$this->request->param('line_type', 0),
            'status' => trim((string)$this->request->param('status', 'all')),
        ];
        $res = $this->repo->bills($filters, ['merchant_scope' => true, 'mer_id' => $merId], $page, $pageSize);
        if (!empty($res['ok'])) {
            $res['data']['mer_id'] = $merId;
        }
        return $this->respond($res);
    }

    /** GET /m6/api/profit/settle-bill/detail?bill_id=&page=&pageSize= */
    public function detail()
    {
        [$merId] = $this->scope();
        if ($merId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $res = $this->repo->billDetail(
            (int)$this->request->param('bill_id', 0),
            ['merchant_scope' => true, 'mer_id' => $merId],
            $page,
            $pageSize
        );
        return $this->respond($res);
    }

    /** GET /m6/api/profit/settle-bill/withdrawable */
    public function withdrawable()
    {
        [$merId] = $this->scope();
        if ($merId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        return $this->respond($this->repo->withdrawable($merId));
    }

    /** POST /m6/api/profit/settle-bill/withdraw-apply  {amount, request_id, financial_type?, remark?} */
    public function withdrawApply()
    {
        [$merId, $adminId] = $this->scope();
        if ($merId <= 0 || $adminId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        $ctx = [];
        try {
            $ctx = (array)$this->request->v6Merchant();
        } catch (\Throwable $e) {
            $ctx = [];
        }
        $res = $this->repo->withdrawApply($merId, $adminId, $ctx, [
            'amount' => $this->request->param('amount', ''),
            'request_id' => $this->request->param('request_id', ''),
            'financial_type' => $this->request->param('financial_type', ''),
            'remark' => $this->request->param('remark', ''),
        ]);
        return $this->respond($res);
    }

    // ------------------------------------------------------------------

    private function scope(): array
    {
        $merId = 0;
        $adminId = 0;
        try {
            $merId = (int)$this->request->merId();
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
            $merId = 0;
            $adminId = 0;
        }
        return [$merId, $adminId];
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
