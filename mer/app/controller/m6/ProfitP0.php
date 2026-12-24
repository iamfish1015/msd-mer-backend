<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「我的分润方案 / 账单 / 争议」P0 接口（T3）
// +----------------------------------------------------------------------
// | 路由：route/m6-profit-p0.fragment.php（独立 fragment，先于 route/m6.php 载入）
// |
// | GET  profit/plan              profit.view       我的分润方案（只读：方案卡 + 合作线 + 待确认变更）
// | POST profit/plan/apply        profit.line.edit  申请调比例/加线（仅店主；走变更单）
// | GET  profit/change/pending    profit.view       待确认的平台变更卡
// | POST profit/change/confirm    profit.line.edit  确认平台变更（仅店主 agree/reject/revise）
// | GET  profit/bill/list         profit.bill.view  月账单列表（本店；账期/状态/版本筛选）
// | GET  profit/bill/detail       profit.bill.view  月账单详情（逐单 + rate_display）
// | POST profit/bill/dispute/create  profit.view    提交争议（7 天争议期）
// | GET  profit/bill/dispute/list    profit.view    争议列表（本店）
// | GET  product/profit-summary   product.view      商品维度 销售/成本/分润/毛利（缺 profit.bill.view 降级不 403）
// |
// | 铁律：mer_id 只取 token；员工整页只读；跨商户 403/404。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\ProfitLineException;
use app\common\services\v6\finance\ProfitP0Caliber;
use app\common\services\v6\finance\V6ProfitP0MerchantService;
use app\common\services\v6\finance\V6ProfitP0ProductService;
use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class ProfitP0 extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    // ==================================================================
    // 我的分润方案
    // ==================================================================

    /** GET /m6/api/profit/plan */
    public function plan()
    {
        return $this->read('m6/profit/plan', function () {
            return app()->make(V6ProfitP0MerchantService::class)->plan($this->merId(), $this->merchantCtx());
        });
    }

    /** POST /m6/api/profit/plan/apply */
    public function planApply()
    {
        $params = $this->params([
            'change_type', 'line_type', 'staff_id', 'distributor_uid', 'line_id', 'subject_name',
            'platform_rate', 'line_rate', 'reason', 'request_id',
        ]);
        return $this->write('profit/plan/apply', 'profit.plan.apply', $params, function () use ($params) {
            return app()->make(V6ProfitP0MerchantService::class)->planApply($params, $this->merchantCtx());
        });
    }

    /** GET /m6/api/profit/change/pending */
    public function changePending()
    {
        return $this->read('m6/profit/change/pending', function () {
            return app()->make(V6ProfitP0MerchantService::class)->changePending($this->merId());
        });
    }

    /** POST /m6/api/profit/change/confirm */
    public function changeConfirm()
    {
        $params = $this->params(['change_id', 'action', 'reason']);
        return $this->write('profit/change/confirm', 'profit.change.confirm', $params, function () use ($params) {
            return app()->make(V6ProfitP0MerchantService::class)->changeConfirm($params, $this->merchantCtx());
        });
    }

    // ==================================================================
    // 账单 / 争议
    // ==================================================================

    /** GET /m6/api/profit/bill/list */
    public function billList()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('m6/profit/bill/list', function () use ($page, $pageSize) {
            return app()->make(V6ProfitP0MerchantService::class)->billList(
                $this->merId(),
                $this->params(['period', 'status', 'rate_version']),
                $page,
                $pageSize
            );
        });
    }

    /** GET /m6/api/profit/bill/detail */
    public function billDetail()
    {
        return $this->read('m6/profit/bill/detail', function () {
            return app()->make(V6ProfitP0MerchantService::class)->billDetail(
                $this->merId(),
                (int)$this->request->param('bill_id', 0)
            );
        });
    }

    /** POST /m6/api/profit/bill/dispute/create */
    public function disputeCreate()
    {
        $params = $this->params([
            'bill_id', 'order_ref', 'dispute_type', 'amount_disputed_cents', 'content',
        ]);
        $params['evidence_urls'] = (array)$this->request->param('evidence_urls/a', []);
        return $this->write('profit/bill/dispute/create', 'profit.bill.dispute.create', $params, function () use ($params) {
            return app()->make(V6ProfitP0MerchantService::class)->disputeCreate($this->merId(), $params);
        });
    }

    /** GET /m6/api/profit/bill/dispute/list */
    public function disputeList()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('m6/profit/bill/dispute/list', function () use ($page, $pageSize) {
            return app()->make(V6ProfitP0MerchantService::class)->disputeList(
                $this->merId(),
                $this->params(['period', 'status']),
                $page,
                $pageSize
            );
        });
    }

    // ==================================================================
    // 商品维度口径（03 §6）
    // ==================================================================

    /** GET /m6/api/product/profit-summary */
    public function productProfitSummary()
    {
        return $this->read('m6/product/profit-summary', function () {
            $hasProfitPerm = false;
            $hasCostPerm = false;
            try {
                /** @var V6MerchantContextService $ctxSvc */
                $ctxSvc = app()->make(V6MerchantContextService::class);
                $ctx = $ctxSvc->resolve((int)$this->request->adminId());
                $hasProfitPerm = $ctxSvc->can($ctx, 'profit.bill.view');
                $hasCostPerm = $ctxSvc->can($ctx, 'product.cost.view');
            } catch (\Throwable $e) {
                $hasProfitPerm = false;
                $hasCostPerm = false;
            }
            // 服务层先按「全量」计算，再由控制器按权限码裁剪（成本/净利=product.cost.view；毛利/分润=profit.bill.view；店主天然全有）
            $res = app()->make(V6ProfitP0ProductService::class)->summary(
                $this->params(['product_id', 'sku_unique', 'period', 'date_from', 'date_to']),
                $this->merId(),
                true
            );
            $d = (array)($res['data'] ?? []);
            $profitKeys = ['gross_cents', 'platform_cents', 'distributor_cents', 'staff_cents', 'merchant_net_cents', 'rounding_cents', 'zero_profit_count'];
            $costKeys = ['supply_cents', 'delivery_cents', 'packing_cents', 'cost_total_cents'];
            $addDegraded = [];
            if (!$hasProfitPerm) {
                $d['profit'] = null;
                $d['rate'] = ['natural' => null, 'lines' => []];
                $addDegraded[] = 'profit_perm_denied';
            }
            if (!$hasCostPerm) {
                $d['cost'] = null;
                if (is_array($d['profit'] ?? null)) {
                    $d['profit']['merchant_net_cents'] = null;
                }
                $addDegraded[] = 'cost_perm_denied';
            }
            if ((!$hasProfitPerm || !$hasCostPerm) && isset($d['products']) && is_array($d['products'])) {
                foreach ($d['products'] as &$row) {
                    if (!$hasProfitPerm) {
                        foreach ($profitKeys as $k) {
                            if (array_key_exists($k, $row)) $row[$k] = null;
                        }
                    }
                    if (!$hasCostPerm) {
                        foreach ($costKeys as $k) {
                            if (array_key_exists($k, $row)) $row[$k] = null;
                        }
                        if (array_key_exists('merchant_net_cents', $row)) $row['merchant_net_cents'] = null;
                    }
                }
                unset($row);
            }
            if ((!$hasProfitPerm || !$hasCostPerm) && isset($d['totals']) && is_array($d['totals'])) {
                if (!$hasProfitPerm) {
                    foreach ($profitKeys as $k) {
                        if (array_key_exists($k, $d['totals'])) $d['totals'][$k] = null;
                    }
                }
                if (!$hasCostPerm) {
                    foreach ($costKeys as $k) {
                        if (array_key_exists($k, $d['totals'])) $d['totals'][$k] = null;
                    }
                    if (array_key_exists('merchant_net_cents', $d['totals'])) $d['totals']['merchant_net_cents'] = null;
                }
            }
            $d['profit_perm'] = $hasProfitPerm;
            $d['cost_perm'] = $hasCostPerm;
            $deg = array_merge((array)($res['degraded'] ?? []), $addDegraded);
            if (is_array($d['cost'] ?? null) && (in_array('delivery_cost_missing', $deg, true) || in_array('packing_cost_missing', $deg, true))) {
                $d['cost']['degraded_hint'] = '成本明细未配置/未确认，毛利偏高（不补 0）';
            }
            $res['data'] = $d;
            $res['degraded'] = array_values(array_unique($deg));
            return $res;
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function merId(): int
    {
        try {
            return (int)$this->request->merId();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function params(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = trim((string)$this->request->param($k, ''));
        }
        return $out;
    }

    /** 商户操作人上下文（mer_id 只来自 token） */
    private function merchantCtx(): array
    {
        $ctx = [];
        try {
            $ctx = (array)$this->request->v6Merchant();
        } catch (\Throwable $e) {
            $ctx = [];
        }
        $admin = (array)($ctx['admin'] ?? []);
        return [
            'scope' => 'merchant',
            'operator_type' => 'merchant_admin',
            'operator_id' => (int)($admin['merchant_admin_id'] ?? 0),
            'admin' => $admin,
            'is_super' => false,
            'is_owner' => !empty($ctx['is_owner']),
            'role_name' => (string)($ctx['role_name'] ?? ''),
            'mer_id' => $this->merId(),
            'ip' => (string)$this->request->ip(),
        ];
    }

    private function read(string $api, callable $fn)
    {
        try {
            $res = $fn();
        } catch (ProfitLineException $e) {
            $this->trace($api, $e->status, ['code' => $e->errorCode]);
            $data = (array)$e->data;
            if ($e->field !== '' && !isset($data['field'])) $data['field'] = $e->field;
            return V6Support::err($e->status, $e->errorCode, $e->getMessage(), $data ?: null);
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        } catch (\Throwable $e) {
            try {
                Log::error('[m6profit.p0] ' . $api . ' uncaught: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            $this->trace($api, 500, ['code' => 'INTERNAL_ERROR']);
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试', ['api' => $api]);
        }
        $this->trace($api, 200, ['degraded' => $res['degraded'] ?? []]);
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (array)($res['degraded_detail'] ?? []),
        ]);
    }

    private function write(string $api, string $action, array $params, callable $fn)
    {
        $ctx = $this->merchantCtx();
        if ((int)$ctx['operator_id'] <= 0 || (int)$ctx['mer_id'] <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $meta = [
            'operator_type' => 'merchant_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => (int)$ctx['mer_id'],
        ];
        $res = V6WriteSupport::run($action, 'merchant', $params, $meta, function () use ($fn) {
            try {
                $r = $fn();
            } catch (ProfitLineException $e) {
                throw new V6WriteException($e->status, $e->errorCode, $e->getMessage(), (array)$e->data);
            }
            return ['data' => $r['data'] ?? $r, 'degraded' => (array)($r['degraded'] ?? [])];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) $body['replayed'] = true;
        $this->trace($api, (int)($res['http'] ?? 200), ['action' => $action, 'replayed' => !empty($res['replayed'])]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function trace(string $api, int $http, array $ctx): void
    {
        try {
            Log::info('[m6profit.p0] ' . $api, array_merge([
                'http' => $http,
                'mer_id' => $this->merId(),
                'caliber' => ProfitP0Caliber::VERSION,
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
