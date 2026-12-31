<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「财务」接口（提现审批 + 打款登记 + 对账差异）
// +----------------------------------------------------------------------
// | 批次：settle-weekly-pay（资金闭环 R4）｜2026-12-19
// |
// | 路由（见 route-append-weekly-pay.txt，**不改 route/v6.php 既有行**，由 lead 合并）：
// |   GET  finance/withdraw/list     profit.settle.view   （平台看提现申请）
// |   GET  finance/withdraw/detail   profit.settle.view
// |   POST finance/withdraw/decide   profit.settle.audit  ← 通过/驳回（驳回必填原因）
// |   POST finance/withdraw/pay      profit.settle.audit  ← 只登记打款，不自动转账
// |   GET  finance/reconcile/diff    profit.settle.view   （批次/明细/打款三边差异）
// |
// | 铁律：控制器不含 SQL；写接口 X-Idempotency-Key 幂等 + 事务 + 审计；
// |       未登录 401 / 缺码 403+data.missing / 红线仅超管（中间件 + 服务层双闸）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6\finance\V6FinanceSupport;
use app\common\services\v6\finance\V6PlatformWithdrawService;
use app\common\services\v6\finance\V6ReconcileDiffService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class Finance extends BaseController
{
    // ==================================================================
    // 只读
    // ==================================================================

    /** GET /v6/api/finance/withdraw/list?status=&period=&date_from=&date_to=&mer_id=&keyword=&financial_status=&page=&pageSize= */
    public function withdrawList()
    {
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $params = $this->params(['status', 'period', 'date_from', 'date_to', 'mer_id', 'keyword', 'financial_status']);
        /** @var V6PlatformWithdrawService $svc */
        $svc = app()->make(V6PlatformWithdrawService::class);
        $res = $svc->list($params, $page, $pageSize);
        return $this->respond('v6/finance/withdraw/list', $res, [
            'page' => $page,
            'pageSize' => $pageSize,
            'status' => $params['status'] ?? '',
        ]);
    }

    /** GET /v6/api/finance/withdraw/detail?financial_id= */
    public function withdrawDetail()
    {
        $financialId = (int)$this->request->param('financial_id', 0);
        /** @var V6PlatformWithdrawService $svc */
        $svc = app()->make(V6PlatformWithdrawService::class);
        $res = $svc->detail($financialId);
        return $this->respond('v6/finance/withdraw/detail', $res, ['financial_id' => $financialId]);
    }

    /** GET /v6/api/finance/reconcile/diff?period=&date_from=&date_to=&period_start=&period_end= */
    public function reconcileDiff()
    {
        $params = $this->params(['period', 'date_from', 'date_to', 'period_start', 'period_end']);
        /** @var V6ReconcileDiffService $svc */
        $svc = app()->make(V6ReconcileDiffService::class);
        $res = $svc->diff($params);
        return $this->respond('v6/finance/reconcile/diff', $res, ['period' => $params['period'] ?? '']);
    }

    // ==================================================================
    // 写（红线：仅超管）
    // ==================================================================

    /**
     * POST /v6/api/finance/withdraw/decide
     * body: {financial_id, approve:1|0, reason?, request_id?}
     */
    public function withdrawDecide()
    {
        $financialId = (int)$this->request->param('financial_id', 0);
        $approveRaw = $this->request->param('approve', null);
        $approve = in_array((string)$approveRaw, ['1', 'true', 'yes'], true);
        $reason = trim((string)$this->request->param('reason', ''));
        $requestId = trim((string)$this->request->param('request_id', $this->request->header('x-idempotency-key', '')));
        if ($approveRaw === null) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 approve（1 通过 / 0 驳回）', ['field' => 'approve']);
        }
        $params = [
            'financial_id' => $financialId,
            'approve' => $approve ? 1 : 0,
            'reason' => $reason,
            'request_id' => $requestId,
        ];
        return $this->write('finance/withdraw/decide', 'finance.withdraw.decide', $params, function (array $params, array $ctx) {
            /** @var V6PlatformWithdrawService $svc */
            $svc = app()->make(V6PlatformWithdrawService::class);
            return $this->unwrap($svc->decide((int)$params['financial_id'], (int)$params['approve'] === 1, (string)$params['reason'], $ctx));
        });
    }

    /**
     * POST /v6/api/finance/withdraw/pay
     * body: {financial_id, voucher_no, voucher_url?, pay_time?, remark?, request_id?}
     */
    public function withdrawPay()
    {
        $financialId = (int)$this->request->param('financial_id', 0);
        $input = [
            'voucher_no' => $this->request->param('voucher_no', ''),
            'voucher_url' => $this->request->param('voucher_url', ''),
            'pay_time' => $this->request->param('pay_time', ''),
            'remark' => $this->request->param('remark', ''),
            'request_id' => $this->request->param('request_id', $this->request->header('x-idempotency-key', '')),
        ];
        $params = array_merge(['financial_id' => $financialId], $input);
        return $this->write('finance/withdraw/pay', 'finance.withdraw.pay', $params, function (array $params, array $ctx) use ($financialId, $input) {
            /** @var V6PlatformWithdrawService $svc */
            $svc = app()->make(V6PlatformWithdrawService::class);
            return $this->unwrap($svc->pay($financialId, $input, $ctx));
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function params(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = trim((string)$this->request->param($k, ''));
        }
        return $out;
    }

    /**
     * 把服务层 ['ok'=>true,'data'=>...] 信封拆成 write() 需要的结构；
     * ok=false 转 V6WriteException（由 V6WriteSupport::run 统一出错误信封）。
     */
    private function unwrap(array $r): array
    {
        if (array_key_exists('ok', $r)) {
            if (empty($r['ok'])) {
                throw new V6WriteException(
                    (int)($r['http'] ?? 400),
                    (string)($r['code'] ?? 'PARAM_INVALID'),
                    (string)($r['msg'] ?? '参数错误'),
                    array_merge((array)($r['data'] ?? []), isset($r['field']) && $r['field'] !== '' ? ['field' => (string)$r['field']] : [])
                );
            }
            return ['data' => $r['data'] ?? null, 'degraded' => (array)($r['degraded'] ?? [])];
        }
        return ['data' => $r];
    }

    /** 平台操作人上下文（mer_id 不由前端决定） */
    private function platformCtx(): array
    {
        $admin = [];
        $adminId = 0;
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
            $admin = [];
            $adminId = 0;
        }
        return [
            'scope' => 'platform',
            'operator_type' => 'platform_admin',
            'operator_id' => $adminId,
            'admin' => $admin,
            'is_super' => V6PlatformPermService::isSuper($admin),
            'mer_id' => 0,
        ];
    }

    /**
     * 写接口统一通道：幂等（X-Idempotency-Key / request_id）→ Service → 统一信封。
     */
    private function write(string $api, string $action, array $params, callable $fn)
    {
        $ctx = $this->platformCtx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        // 双闸（路由 _perm 之外再校验一次，防路由漏挂）：超管或持 profit.settle.audit 的账号可执行
        if (!\app\common\services\v6\V6PlatformPermService::allows((array)($ctx['admin'] ?? []), 'profit.settle.audit')) {
            return json(V6WriteSupport::errBody(403, 'PERM_DENIED', '提现审批/打款需权限「提现/打款审核」（profit.settle.audit）', [
                'missing' => 'profit.settle.audit',
            ]), 403);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => 0,
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn, $params, $ctx) {
            $r = $fn($params, $ctx);
            if ($r instanceof V6WriteException) {
                throw $r;
            }
            // 闭包返回 ['data'=>..., 'degraded'=>...] 结构时原样透传（避免二次包裹）
            if (is_array($r) && array_key_exists('data', $r)) {
                return $r;
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $this->trace($api, (int)($res['http'] ?? 200), [
            'action' => $action,
            'replayed' => !empty($res['replayed']),
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function respond(string $api, array $res, array $ctx = [])
    {
        if (!empty($res['ok'])) {
            $this->trace($api, 200, array_merge($ctx, ['degraded' => $res['degraded'] ?? []]));
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
                'degraded_detail' => (array)($res['degraded_detail'] ?? []),
            ]);
        }
        $http = (int)($res['http'] ?? 400);
        $code = (string)($res['code'] ?? 'PARAM_INVALID');
        $msg = (string)($res['msg'] ?? '参数错误');
        $data = (array)($res['data'] ?? []);
        if (isset($res['field']) && $res['field'] !== '') {
            $data['field'] = (string)$res['field'];
        }
        $this->trace($api, $http, array_merge($ctx, ['code' => $code, 'field' => $data['field'] ?? '']));
        return V6Support::err($http, $code, $msg, $data ?: null);
    }

    private function trace(string $api, int $http, array $ctx): void
    {
        try {
            Log::info('[v6w.weekly-pay] ' . $api, array_merge([
                'http' => $http,
                'at' => V6FinanceSupport::now(),
            ], $ctx));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
