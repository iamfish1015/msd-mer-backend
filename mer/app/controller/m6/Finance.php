<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「财务」接口（K 域：资金流水 / 提现 / 对账）
// +----------------------------------------------------------------------
// | 路由（见 patch/route-append-finance.txt，**不改 route/m6.php**，由 lead 合并）：
// |   GET  finance/capital/list   finance.recon.view（仅店主或显式授权财务对账码）
// |   GET  withdraw/list          withdraw.view（红线码：仅店主）
// |   POST withdraw/apply         withdraw.view（红线码：仅店主）
// |   GET  finance/reconcile      finance.recon.view
// |   GET  finance/account        finance.recon.view（只读脱敏）
// |   POST finance/account/save   withdraw.view（红线码：仅店主）
// | 鉴权：V6MerchantAuthMiddleware（merchant token，mer_id 强绑定 + option['_perm'] fail-closed）。
// | 隔离：mer_id 只取会话（request->merId()），前端传 mer_id 一律忽略。
// | 写接口：POST withdraw/apply 幂等（request_id）+ 事务（行锁 + 余额复核）+ 审计（operate_log）。
// | 不进本控制器：bill/list、bill/summary、customer/list —— 已由 W1-be-read 交付，本波次复用不重复实现。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6Support;
use app\common\services\v6\finance\V6FinanceSupport;
use app\common\services\v6\finance\V6MerchantFinanceService;
use app\common\services\v6\finance\V6SettleAccountService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class Finance extends BaseController
{
    /** @var V6MerchantFinanceService */
    private $svc;

    public function __construct(App $app, V6MerchantFinanceService $svc)
    {
        parent::__construct($app);
        $this->svc = $svc;
    }

    /** GET /m6/api/finance/capital/list?period=&type=&keyword=&page=&pageSize= */
    public function capitalList()
    {
        [$merId, $adminId] = $this->scope();
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $params = $this->params(['period', 'date_from', 'date_to', 'type', 'keyword']);
        $res = $this->svc->capitalList($merId, $params, $page, $pageSize);
        return $this->respond('m6/finance/capital/list', $res, $merId, $adminId, [
            'page' => $page, 'pageSize' => $pageSize, 'type' => $params['type'] ?? '',
        ]);
    }

    /** GET /m6/api/withdraw/list?status=&page=&pageSize= */
    public function withdrawList()
    {
        [$merId, $adminId] = $this->scope();
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $params = $this->params(['status']);
        $res = $this->svc->withdrawList($merId, $params, $page, $pageSize);
        return $this->respond('m6/withdraw/list', $res, $merId, $adminId, [
            'page' => $page, 'pageSize' => $pageSize, 'status' => $params['status'] ?? '',
        ]);
    }

    /**
     * POST /m6/api/withdraw/apply
     * body: { amount: "100.00", request_id: "8–64位幂等键", financial_type?: 1|2|3, remark? }
     * 幂等：同 request_id 重复提交返回首次结果（idempotent=true，不重复扣款）。
     */
    public function withdrawApply()
    {
        [$merId, $adminId] = $this->scope();
        $input = [
            'amount' => $this->request->param('amount', ''),
            'request_id' => $this->request->param('request_id', ''),
            'financial_type' => $this->request->param('financial_type', ''),
            'remark' => $this->request->param('remark', ''),
        ];
        $ctx = [];
        try {
            $ctx = (array)$this->request->v6Merchant();
        } catch (\Throwable $e) {
            $ctx = [];
        }
        $res = $this->svc->withdrawApply($merId, $adminId, $ctx, $input);
        return $this->respond('m6/withdraw/apply', $res, $merId, $adminId, [
            'amount' => is_scalar($input['amount']) ? (string)$input['amount'] : '',
            'has_request_id' => trim((string)$input['request_id']) !== '',
        ]);
    }

    /** GET /m6/api/finance/reconcile?period=&diff_type=&page=&pageSize= */
    public function reconcile()
    {
        [$merId, $adminId] = $this->scope();
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $params = $this->params(['period', 'date_from', 'date_to', 'diff_type']);
        $res = $this->svc->reconcile($merId, $params, $page, $pageSize);
        return $this->respond('m6/finance/reconcile', $res, $merId, $adminId, [
            'page' => $page, 'pageSize' => $pageSize, 'diff_type' => $params['diff_type'] ?? '',
        ]);
    }

    // ------------------------------------------------------------------
    // 收款账户（settle-weekly-pay 新增）：读取脱敏 / 保存加密
    // ------------------------------------------------------------------

    /** GET /m6/api/finance/account — 商户收款账户（只回后四位 + 掩码） */
    public function accountGet()
    {
        [$merId, $adminId] = $this->scope();
        /** @var V6SettleAccountService $accSvc */
        $accSvc = app()->make(V6SettleAccountService::class);
        try {
            $res = $accSvc->get($merId);
        } catch (V6WriteException $e) {
            $res = [
                'ok' => false,
                'http' => $e->getHttp(),
                'code' => $e->getErrorCode(),
                'msg' => $e->getMessage(),
                'data' => (array)$e->getData(),
            ];
        }
        return $this->respond('m6/finance/account', $res, $merId, $adminId, []);
    }

    /**
     * POST /m6/api/finance/account/save
     * body: {account_type:1|2|3, holder_name, bank_name?, account_no?, wechat?, alipay?, qr_code?, is_default?:0|1, request_id?}
     * 幂等：X-Idempotency-Key / request_id（同键重放返回首次回执）；账号加密存储，回读只给后四位。
     */
    public function accountSave()
    {
        [$merId, $adminId] = $this->scope();
        $input = [
            'account_type' => $this->request->param('account_type', ''),
            'holder_name' => $this->request->param('holder_name', ''),
            'bank_name' => $this->request->param('bank_name', ''),
            'account_no' => $this->request->param('account_no', ''),
            'wechat' => $this->request->param('wechat', ''),
            'alipay' => $this->request->param('alipay', ''),
            'qr_code' => $this->request->param('qr_code', ''),
            'is_default' => $this->request->param('is_default', '1'),
            'request_id' => trim((string)$this->request->param('request_id', $this->request->header('x-idempotency-key', ''))),
        ];
        if ($merId <= 0 || $adminId <= 0) {
            return V6Support::err(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        $ctx = [];
        try {
            $ctx = (array)$this->request->v6Merchant();
        } catch (\Throwable $e) {
            $ctx = [];
        }
        $meta = [
            'operator_type' => 'merchant_admin',
            'operator_id' => $adminId,
            'mer_id' => $merId,
        ];
        // 幂等键参与指纹；同键重放直接返回首次回执（不重复写审计）
        $params = $input;
        /** @var V6SettleAccountService $accSvc */
        $accSvc = app()->make(V6SettleAccountService::class);
        $res = V6WriteSupport::run('finance.account.save', 'merchant', $params, $meta, function () use ($accSvc, $merId, $adminId, $ctx, $input) {
            $r = $accSvc->save($merId, $adminId, $ctx, $input);
            if (isset($r['ok']) && $r['ok'] === false) {
                $e = new V6WriteException((int)($r['http'] ?? 400), (string)($r['code'] ?? 'PARAM_INVALID'), (string)($r['msg'] ?? '参数错误'), (array)($r['data'] ?? []));
                throw $e;
            }
            return ['data' => $r['data'], 'degraded' => (array)($r['degraded'] ?? [])];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $this->trace('m6/finance/account/save', (int)($res['http'] ?? 200), $merId, $adminId, [
            'replayed' => !empty($res['replayed']),
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /** 会话身份（mer_id 只来自 token，前端传参一律忽略） */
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

    private function params(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = trim((string)$this->request->param($k, ''));
        }
        return $out;
    }

    private function respond(string $api, array $res, int $merId, int $adminId, array $ctx = [])
    {
        if (!empty($res['ok'])) {
            $this->trace($api, 200, $merId, $adminId, array_merge($ctx, ['degraded' => $res['degraded'] ?? []]));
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
        $this->trace($api, $http, $merId, $adminId, array_merge($ctx, ['code' => $code, 'field' => $data['field'] ?? '']));
        return V6Support::err($http, $code, $msg, $data ?: null);
    }

    /** 留痕：不含金额明文（金额在响应里给前端，日志只留是否存在/类型） */
    private function trace(string $api, int $http, int $merId, int $adminId, array $ctx): void
    {
        try {
            Log::info('[v6w3.finance] ' . $api, array_merge([
                'http' => $http,
                'mer_id' => $merId,
                'admin_id' => $adminId,
                'at' => V6FinanceSupport::now(),
            ], $ctx));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
