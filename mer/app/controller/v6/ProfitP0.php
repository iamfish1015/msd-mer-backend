<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润与结算 · P0」接口（T3：账单中心 / 扎账锁 / 调整项 / 争议 / 比例版本）
// +----------------------------------------------------------------------
// | 路由：route/v6-profit-p0.fragment.php（独立 fragment，先于 route/v6.php 载入 → 不会被 Route::miss 吃掉）
// |
// | GET  profit/p0/bill/list        profit.bill.view     月账单列表（账单头；支持账期/主体/状态/版本筛选）
// | GET  profit/bill/detail         profit.bill.view     账单详情（头 + 明细 + 汇总 + 争议）
// | POST profit/bill/generate       profit.settle.view   生成/重算（调 T2 仓储；幂等；不直写 bill 表）
// | GET  profit/bill/export         profit.bill.view     导出 CSV（含 rate_display / rate_version 列）
// | POST profit/rate-version/list  profit.rule.view     比例版本列表（账单页版本筛选下拉）
// | GET  profit/rate-version/detail profit.rule.view     版本详情（含 prev/next/diff/影响行数）
// | GET  profit/lock/list           profit.bill.view     扎账锁列表（含上期状态/规则说明）
// | POST profit/lock/apply          profit.settle.audit  扎账（红线仅超管；幂等）
// | POST profit/lock/unlock         profit.settle.audit  解锁（红线仅超管 + 双人复核）
// | GET  profit/adjust/list         profit.bill.view     调整项列表
// | POST profit/adjust/create       profit.rule.edit     新增调整项（红线仅超管）
// | GET  profit/dispute/list        profit.bill.view     争议单列表
// | POST profit/dispute/decide      profit.settle.audit   争议裁定（红线仅超管；生成 adjust，不重算账单）
// | GET  profit/p0/consistency      profit.bill.view     商品口径 ↔ 账单 对齐校验（对账中心用）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\ProfitLineException;
use app\common\services\v6\finance\ProfitP0Caliber;
use app\common\services\v6\finance\V6ProfitP0BillService;
use app\common\services\v6\finance\V6ProfitP0OpsService;
use app\common\services\v6\finance\V6ProfitP0ProductService;
use app\common\services\v6\V6PlatformPermService;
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
    // 账单
    // ==================================================================

    /** GET /v6/api/profit/p0/bill/list */
    public function billList()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('v6/profit/p0/bill/list', function () use ($page, $pageSize) {
            return app()->make(V6ProfitP0BillService::class)->billList($this->params([
                'period', 'subject_type', 'mer_id', 'status', 'rate_version', 'keyword', 'sort', 'order',
            ]), $page, $pageSize);
        });
    }

    /** GET /v6/api/profit/bill/detail?bill_id= */
    public function billDetail()
    {
        return $this->read('v6/profit/bill/detail', function () {
            return app()->make(V6ProfitP0BillService::class)->billDetail((int)$this->request->param('bill_id', 0));
        });
    }

    /** POST /v6/api/profit/bill/generate {period, subject_type?, dry_run?} */
    public function billGenerate()
    {
        $params = $this->params(['period', 'subject_type', 'dry_run']);
        return $this->write('profit/bill/generate', 'profit.bill.generate', $params, function () use ($params) {
            return app()->make(V6ProfitP0BillService::class)->billGenerate($params);
        });
    }

    /** GET /v6/api/profit/bill/export?period=&subject_type=&format=csv */
    public function billExport()
    {
        $api = 'v6/profit/bill/export';
        try {
            $res = app()->make(V6ProfitP0BillService::class)->billExport($this->params(['period', 'subject_type', 'format']));
            $this->trace($api, 200, ['rows' => (int)$res['rows']]);
            $resp = response($res['content'], 200, ['Content-Type' => 'text/csv; charset=utf-8']);
            $resp->header([
                'Content-Disposition' => 'attachment; filename="' . $res['filename'] . '"',
                'Cache-Control' => 'no-store',
            ]);
            return $resp;
        } catch (ProfitLineException $e) {
            $this->trace($api, $e->status, ['code' => $e->errorCode]);
            return V6Support::err($e->status, $e->errorCode, $e->getMessage(), $e->data ?: null);
        } catch (\Throwable $e) {
            $this->trace($api, 500, ['code' => 'INTERNAL_ERROR']);
            return V6Support::err(500, 'INTERNAL_ERROR', '导出失败，请稍后重试');
        }
    }

    /** POST /v6/api/profit/rate-version/list */
    public function rateVersionList()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('v6/profit/rate-version/list', function () use ($page, $pageSize) {
            return app()->make(V6ProfitP0BillService::class)->rateVersionList($this->params([
                'scope_type', 'mer_id', 'line_id', 'period',
            ]), $page, $pageSize);
        });
    }

    /** GET /v6/api/profit/rate-version/detail?rate_version_id= */
    public function rateVersionDetail()
    {
        return $this->read('v6/profit/rate-version/detail', function () {
            return app()->make(V6ProfitP0BillService::class)->rateVersionDetail((int)$this->request->param('rate_version_id', 0));
        });
    }

    // ==================================================================
    // 扎账锁
    // ==================================================================

    /** GET /v6/api/profit/lock/list?year= */
    public function lockList()
    {
        return $this->read('v6/profit/lock/list', function () {
            return app()->make(V6ProfitP0OpsService::class)->lockList($this->params(['year']));
        });
    }

    /** POST /v6/api/profit/lock/apply {period, remark?} */
    public function lockApply()
    {
        $params = $this->params(['period', 'remark']);
        return $this->write('profit/lock/apply', 'profit.lock.apply', $params, function () use ($params) {
            return app()->make(V6ProfitP0OpsService::class)->lockApply($params, $this->platformCtx());
        });
    }

    /** POST /v6/api/profit/lock/unlock {lock_id, reason, checker_admin_id} */
    public function lockUnlock()
    {
        $params = $this->params(['lock_id', 'reason', 'checker_admin_id']);
        return $this->write('profit/lock/unlock', 'profit.lock.unlock', $params, function () use ($params) {
            return app()->make(V6ProfitP0OpsService::class)->lockUnlock($params, $this->platformCtx());
        });
    }

    // ==================================================================
    // 调整项 / 争议
    // ==================================================================

    /** GET /v6/api/profit/adjust/list */
    public function adjustList()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('v6/profit/adjust/list', function () use ($page, $pageSize) {
            return app()->make(V6ProfitP0OpsService::class)->adjustList($this->params([
                'period', 'subject_type', 'mer_id', 'status', 'adjust_type',
            ]), $page, $pageSize);
        });
    }

    /** POST /v6/api/profit/adjust/create */
    public function adjustCreate()
    {
        $params = $this->params([
            'period', 'target_period', 'subject_type', 'subject_id', 'mer_id', 'order_id',
            'adjust_type', 'amount_cents', 'reason', 'source_type', 'source_ref', 'rate_version',
        ]);
        return $this->write('profit/adjust/create', 'profit.adjust.create', $params, function () use ($params) {
            $ctx = $this->platformCtx();
            $ctx['request_id'] = trim((string)$this->request->header('x-idempotency-key', ''));
            return app()->make(V6ProfitP0OpsService::class)->adjustCreate($params, $ctx);
        });
    }

    /** GET /v6/api/profit/dispute/list */
    public function disputeList()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return $this->read('v6/profit/dispute/list', function () use ($page, $pageSize) {
            return app()->make(V6ProfitP0OpsService::class)->disputeList($this->params([
                'period', 'subject_type', 'status', 'bill_id',
            ]), $page, $pageSize);
        });
    }

    /** POST /v6/api/profit/dispute/decide */
    public function disputeDecide()
    {
        $params = $this->params(['dispute_id', 'decision', 'decision_amount_cents', 'decision_remark', 'adjust_period']);
        return $this->write('profit/dispute/decide', 'profit.dispute.decide', $params, function () use ($params) {
            return app()->make(V6ProfitP0OpsService::class)->disputeDecide($params, $this->platformCtx());
        });
    }

    /** GET /v6/api/profit/p0/consistency?period=&mer_id= （商品口径 ↔ 账单对齐） */
    public function consistency()
    {
        return $this->read('v6/profit/p0/consistency', function () {
            return app()->make(V6ProfitP0ProductService::class)->billConsistency($this->params(['period', 'mer_id']));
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
            'ip' => (string)$this->request->ip(),
        ];
    }

    /** 只读接口统一出参（Service 返回 ['ok'=>true,'data'=>.., 'degraded'=>..]） */
    private function read(string $api, callable $fn)
    {
        try {
            $res = $fn();
        } catch (ProfitLineException $e) {
            $this->trace($api, $e->status, ['code' => $e->errorCode]);
            $data = (array)$e->data;
            if ($e->field !== '' && !isset($data['field'])) $data['field'] = $e->field;
            return V6Support::err($e->status, $e->errorCode, $e->getMessage(), $data ?: null);
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.p0] ' . $api . ' uncaught: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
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

    /** 写接口统一通道：X-Idempotency-Key 幂等 → Service → 统一信封 */
    private function write(string $api, string $action, array $params, callable $fn)
    {
        $ctx = $this->platformCtx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => (int)($params['mer_id'] ?? 0),
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn) {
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
            $adminId = 0;
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
            Log::info('[v6profit.p0] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'caliber' => ProfitP0Caliber::VERSION,
                'at' => date('Y-m-d H:i:s'),
            ], $ctx));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
