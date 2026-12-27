<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润提现审批」接口（分润两线 · fix wave 1 · W1-F）
// ----------------------------------------------------------------------
// 路由：route/v6-profit-withdraw.fragment.php（fragment，glob 升序先于 route/v6.php 载入）
// 数据源：eb_meishida_withdraw（source='profit'）；状态机/余额语义复用 MeishidaWithdrawRepository
//         （与旧后台 /sys/meishida/settlement/withdraw/{audit,pay} 同源）。
// 权限码（复用现网 CATALOG）：
//   list   ：profit.view | profit.settle.view（分润查看 / 财务提现查看）
//   detail ：profit.settle.audit | profit.rule.edit（红线码·仅超管；返回解密后完整收款账号，必须写审计）
//   decide ：profit.settle.audit | profit.rule.edit（审批通过/驳回）
//   pay    ：profit.settle.audit | profit.rule.edit（登记已打款）
// 写接口统一走 V6WriteSupport::run（X-Idempotency-Key 幂等 + 统一信封）。
// 审计：profit.withdraw.view_account / profit.withdraw.decide / profit.withdraw.pay。
// ----------------------------------------------------------------------
// GET  profit/withdraw/list?status=&keyword=&page=&pageSize=
// GET  profit/withdraw/detail?id=
// POST profit/withdraw/decide {id, approve:0|1, remark}
// POST profit/withdraw/pay    {id, remark?, voucher?}
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ProfitWithdrawService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class ProfitWithdraw extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/withdraw/list?status=&keyword=&page=&pageSize= */
    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $status = $this->request->param('status', '');
        $keyword = $this->request->param('keyword', '');
        $filters = [
            'status' => is_scalar($status) ? trim((string)$status) : '',
            'keyword' => is_scalar($keyword) ? trim((string)$keyword) : '',
        ];
        return $this->read('v6/profit/withdraw/list', function () use ($filters, $page, $pageSize) {
            return $this->svc()->lst($filters, $page, $pageSize);
        });
    }

    /** GET /v6/api/profit/withdraw/detail?id=（解密完整收款账号；每次查看写审计） */
    public function detail()
    {
        $id = (int)$this->request->param('id', 0);
        $ctx = $this->ctx();
        return $this->read('v6/profit/withdraw/detail', function () use ($id, $ctx) {
            return $this->svc()->detail($id, $ctx['operator']);
        }, true);
    }

    /** POST /v6/api/profit/withdraw/decide {id, approve:0|1, remark} */
    public function decide()
    {
        $approve = $this->approveParam();
        if ($approve < 0) {
            return V6Support::err(400, 'PARAM_INVALID', 'approve 只能是 0（驳回）或 1（通过）');
        }
        $remark = $this->request->param('remark', '');
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'approve' => $approve,
            'remark' => is_scalar($remark) ? trim((string)$remark) : '',
        ];
        return $this->write('v6/profit/withdraw/decide', 'profit/withdraw/decide', 'decide', $params, function (array $ctx) use ($params) {
            return $this->svc()->decide((int)$params['id'], (int)$params['approve'], (string)$params['remark'], $ctx['operator']);
        });
    }

    /** POST /v6/api/profit/withdraw/pay {id, remark?, voucher?} */
    public function pay()
    {
        $remark = $this->request->param('remark', '');
        $voucher = $this->request->param('voucher', $this->request->param('pay_voucher', ''));
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'remark' => is_scalar($remark) ? trim((string)$remark) : '',
            'voucher' => is_scalar($voucher) ? trim((string)$voucher) : '',
        ];
        return $this->write('v6/profit/withdraw/pay', 'profit/withdraw/pay', 'pay', $params, function (array $ctx) use ($params) {
            return $this->svc()->pay((int)$params['id'], (string)$params['remark'], (string)$params['voucher'], $ctx['operator']);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function svc(): ProfitWithdrawService
    {
        return app()->make(ProfitWithdrawService::class);
    }

    /** approve 入参：0|1（含 JSON true/false / "0" / "1"）；其它返回 -1 */
    private function approveParam(): int
    {
        $raw = $this->request->param('approve', null);
        if (is_bool($raw)) {
            return $raw ? 1 : 0;
        }
        if (is_int($raw) || is_float($raw)) {
            $n = (int)$raw;
            return ($n === 0 || $n === 1) && (float)$raw === (float)$n ? $n : -1;
        }
        if (is_string($raw)) {
            $s = trim($raw);
            if ($s === '0' || $s === '1') {
                return (int)$s;
            }
        }
        return -1;
    }

    private function ctx(): array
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
            'operator_id' => $adminId,
            'admin' => $admin,
            'operator' => V6WriteSupport::platformOperator($admin, $adminId),
            'is_super' => V6PlatformPermService::isSuper($admin),
            'mer_id' => 0,
        ];
    }

    /** 读接口统一收敛：ValidateException → 400；V6WriteException → 其 http/code；其余 → 500 */
    private function read(string $api, callable $fn, bool $withDegraded = false)
    {
        $degraded = [];
        try {
            $data = $fn();
            if ($withDegraded && is_array($data) && isset($data['degraded']) && is_array($data['degraded'])) {
                $degraded = $data['degraded'];
            }
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.withdraw] ' . $api . ' uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        $this->trace($api, 200, []);
        return V6Support::ok($data, $degraded);
    }

    /** 写统一通道：幂等 + 统一信封；ValidateException → 400 PARAM_INVALID（消息即用户文案） */
    private function write(string $api, string $action, string $shortAction, array $params, callable $fn)
    {
        $ctx = $this->ctx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => 0,
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn, $ctx) {
            try {
                $r = $fn($ctx);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'PARAM_INVALID', $e->getMessage());
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $rowId = (isset($body['data']) && is_array($body['data'])) ? (int)($body['data']['id'] ?? 0) : 0;
        $this->trace($api, (int)($res['http'] ?? 200), [
            'action' => $shortAction,
            'replayed' => !empty($res['replayed']),
            'id' => $rowId,
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function trace(string $api, int $http, array $extra): void
    {
        try {
            $adminId = 0;
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
            Log::info('[v6profit.withdraw] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
