<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「分润比例 / 合作线」（M2：走变更单，不直接改生效数据）
// +----------------------------------------------------------------------
// | 角色：R4 profit-full-be｜2026-12-18
// |
// | 路由（见 patch/route-append-profit.txt，由 lead 合并到 route/m6.php 认证组 miss 之前）：
// |   GET  profit/line/list      profit.view      本店方案 + 生效合作线 + 进行中变更单
// |   GET  profit/change/list    profit.view      本店变更单记录（服务端强制 mer_id=token）
// |   GET  profit/change/detail  profit.view      本店变更单详情（跨店 403）
// |   POST profit/change/create  profit.line.edit 提交合作线变更（红线=仅店主，待平台超管审批）
// |   POST profit/change/cancel  profit.line.edit 撤销本人草稿/待审
// |   POST profit/line/save      profit.line.edit 新增/修改合作线（内部=变更单，待审批）
// |   POST profit/line/delete    profit.line.edit 删除合作线（内部=变更单，待审批）
// |
// | 越权红线：mer_id 只取 token 上下文（V6MerchantAuthMiddleware 注入），前端传 mer_id 一律忽略；
// |           跨店 detail/cancel → 403 TENANT_MISMATCH；写接口幂等 + 事务 + 审计。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\finance\V6FinanceSupport;
use app\common\services\v6\finance\V6ProfitChangeService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class ProfitLine extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /m6/api/profit/line/list */
    public function lineList()
    {
        $merId = $this->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        /** @var V6ProfitChangeService $svc */
        $svc = app()->make(V6ProfitChangeService::class);
        try {
            $res = $svc->lineList($merId);
            return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
                'degraded_detail' => (array)($res['degraded_detail'] ?? []),
            ]);
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        }
    }

    /** GET /m6/api/profit/change/list?period=&status=&page=&pageSize= */
    public function changeList()
    {
        $merId = $this->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        [$page, $pageSize] = V6FinanceSupport::pageParams($this->request);
        $params = [
            'period' => trim((string)$this->request->param('period', '')),
            'date_from' => trim((string)$this->request->param('date_from', '')),
            'date_to' => trim((string)$this->request->param('date_to', '')),
            'status' => trim((string)$this->request->param('status', '')),
            'mer_id' => (string)$merId, // 服务端强制本店
            'source' => trim((string)$this->request->param('source', 'change')),
        ];
        $orderBy = V6FinanceSupport::orderBy($this->request, V6ProfitChangeService::CHANGE_SORT, 'at', 'desc');
        /** @var V6ProfitChangeService $svc */
        $svc = app()->make(V6ProfitChangeService::class);
        $res = $svc->changeList($params, $page, $pageSize, $orderBy);
        if (empty($res['ok'])) {
            return V6Support::err((int)($res['http'] ?? 400), (string)($res['code'] ?? 'PARAM_INVALID'), (string)($res['msg'] ?? '参数错误'),
                isset($res['field']) ? ['field' => (string)$res['field']] : null);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (array)($res['degraded_detail'] ?? []),
        ]);
    }

    /** GET /m6/api/profit/change/detail?change_id= */
    public function changeDetail()
    {
        $merId = $this->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $changeId = (int)$this->request->param('change_id', 0);
        if ($changeId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 change_id', ['field' => 'change_id']);
        }
        /** @var V6ProfitChangeService $svc */
        $svc = app()->make(V6ProfitChangeService::class);
        try {
            $res = $svc->detail($changeId);
        } catch (V6WriteException $e) {
            return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
        }
        if ((int)($res['change']['mer_id'] ?? 0) !== $merId) {
            // 口径与 V6MerchantAuthMiddleware 一致：跨店 = TENANT_MISMATCH
            return V6Support::err(403, 'TENANT_MISMATCH', '跨店访问被拒绝', ['missing' => 'mer.scope']);
        }
        return V6Support::ok($res, [], ['degraded_detail' => []]);
    }

    /** POST /m6/api/profit/change/create  {type, line_id, distributor_uid, distributor_name, platform_rate, distributor_rate, reason} */
    public function changeCreate()
    {
        $merId = $this->merId();
        $ctx = $this->merchantCtx($merId);
        if ((int)$ctx['operator_id'] <= 0 || $merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $params = [
            'type' => trim((string)$this->request->param('type', '')),
            'target_line_id' => (int)$this->request->param('line_id', 0),
            'line_id' => (int)$this->request->param('line_id', 0),
            'distributor_uid' => (int)$this->request->param('distributor_uid', 0),
            'distributor_name' => trim((string)$this->request->param('distributor_name', '')),
            'platform_rate' => trim((string)$this->request->param('platform_rate', '')),
            'distributor_rate' => trim((string)$this->request->param('distributor_rate', '')),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        return $this->write('profit/change/create', 'profit.change.create', $params, $ctx, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            // 商户端没有独立「提交」入口：创建即提交（草稿→待审），等平台超管审批
            $created = $svc->create($params, $ctx);
            $changeId = (int)($created['change']['change_id'] ?? 0);
            if ($changeId <= 0) {
                return $created;
            }
            $submitted = $svc->submit($changeId, $ctx, false);
            return array_merge($created, $submitted);
        });
    }

    /** POST /m6/api/profit/change/cancel  {change_id, reason} */
    public function changeCancel()
    {
        $merId = $this->merId();
        $ctx = $this->merchantCtx($merId);
        if ((int)$ctx['operator_id'] <= 0 || $merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $params = [
            'change_id' => (int)$this->request->param('change_id', 0),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        return $this->write('profit/change/cancel', 'profit.change.cancel', $params, $ctx, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->cancel((int)$params['change_id'], (string)$params['reason'], $ctx);
        });
    }

    /** POST /m6/api/profit/line/save  {line_id?（0=新增）, distributor_uid, distributor_name, platform_rate, distributor_rate, reason} */
    public function lineSave()
    {
        $merId = $this->merId();
        $ctx = $this->merchantCtx($merId);
        if ((int)$ctx['operator_id'] <= 0 || $merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $params = [
            'line_id' => (int)$this->request->param('line_id', 0),
            'distributor_uid' => (int)$this->request->param('distributor_uid', 0),
            'distributor_name' => trim((string)$this->request->param('distributor_name', '')),
            'platform_rate' => trim((string)$this->request->param('platform_rate', '')),
            'distributor_rate' => trim((string)$this->request->param('distributor_rate', '')),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        return $this->write('profit/line/save', 'profit.line.save', $params, $ctx, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->lineSave($params, $ctx);
        });
    }

    /** POST /m6/api/profit/line/delete  {line_id, reason} */
    public function lineDelete()
    {
        $merId = $this->merId();
        $ctx = $this->merchantCtx($merId);
        if ((int)$ctx['operator_id'] <= 0 || $merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $params = [
            'line_id' => (int)$this->request->param('line_id', 0),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        return $this->write('profit/line/delete', 'profit.line.delete', $params, $ctx, function (array $params, array $ctx) {
            /** @var V6ProfitChangeService $svc */
            $svc = app()->make(V6ProfitChangeService::class);
            return $svc->lineDelete($params, $ctx);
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

    /** 商户操作人上下文（mer_id 只来自 token） */
    private function merchantCtx(int $merId): array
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
            'mer_id' => $merId,
        ];
    }

    /** 写接口统一通道（幂等 + 统一信封） */
    private function write(string $api, string $action, array $params, array $ctx, callable $fn)
    {
        $op = V6WriteSupport::merchantOperator($ctx);
        $meta = [
            'operator_type' => $op['type'],
            'operator_id' => (int)$op['id'],
            'mer_id' => (int)$ctx['mer_id'],
        ];
        $res = V6WriteSupport::run($action, 'merchant', $params, $meta, function () use ($fn, $params, $ctx) {
            $r = $fn($params, $ctx);
            if ($r instanceof V6WriteException) {
                throw $r;
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        try {
            Log::info('[m6profit.write] ' . $api, [
                'http' => (int)($res['http'] ?? 200),
                'mer_id' => (int)$ctx['mer_id'],
                'admin_id' => (int)$ctx['operator_id'],
                'replayed' => !empty($res['replayed']),
                'at' => V6FinanceSupport::now(),
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
