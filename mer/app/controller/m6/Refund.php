<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端售后/退款只读接口
// |   GET /m6/api/refund/list    本店退款/售后单列表 + 各状态计数
// |   GET /m6/api/refund/detail  本店退款/售后单详情
// +----------------------------------------------------------------------
// | 权限（路由声明）：after_sale.view|order.view（任一即可）
// | 越权红线：mer_id 只取 token（V6MerchantAuthMiddleware 注入），前端传 mer_id 一律 403；
// |   跨店工单 → 403 CROSS_TENANT_DENIED；不存在 → 404 REFUND_NOT_FOUND（与平台端同构）。
// | 详情里的 can_decide 额外要求 after_sale.audit（无码则按钮不可用，后端 decide 也会 403）。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\M6RefundService;
use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Refund extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /m6/api/refund/list */
    public function lst()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        // 前端若显式传了 mer_id：必须是本店，否则 403（不静默忽略，便于联调发现越权调用）
        $reqMerId = (int)$this->request->param('mer_id', 0);
        if ($reqMerId > 0 && $reqMerId !== $merId) {
            return V6Support::err(403, 'TENANT_MISMATCH', '无权查看其他店铺的售后单', ['missing' => 'mer.scope']);
        }

        [$page, $pageSize] = V6Support::pageParams($this->request);
        $params = [
            'page' => $page,
            'pageSize' => $pageSize,
            'status' => (string)$this->request->param('status', 'all'),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'type' => (string)$this->request->param('type', ''),
            'refund_status' => (string)$this->request->param('refund_status', ''),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
            'sort' => (string)$this->request->param('sort', 'create_time'),
            'order' => (string)$this->request->param('order', 'desc'),
        ];

        /** @var M6RefundService $svc */
        $svc = app()->make(M6RefundService::class);
        $res = $svc->list($merId, $params);
        if (!empty($res['error'])) {
            $e = $res['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data'] ?? null);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }

    /** GET /m6/api/refund/detail?after_sale_id=|refund_id=|id= */
    public function detail()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $reqMerId = (int)$this->request->param('mer_id', 0);
        if ($reqMerId > 0 && $reqMerId !== $merId) {
            return V6Support::err(403, 'TENANT_MISMATCH', '无权查看其他店铺的售后单', ['missing' => 'mer.scope']);
        }
        $id = (int)$this->request->param('after_sale_id', 0);
        if ($id <= 0) {
            $id = (int)$this->request->param('refund_id', 0);
        }
        if ($id <= 0) {
            $id = (int)$this->request->param('id', 0);
        }
        if ($id <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少售后单号（after_sale_id / refund_id / id）', ['field' => 'after_sale_id']);
        }

        /** @var V6MerchantContextService $ctxSvc */
        $ctxSvc = app()->make(V6MerchantContextService::class);
        $canAudit = $ctxSvc->can($ctx, 'after_sale.audit');

        /** @var M6RefundService $svc */
        $svc = app()->make(M6RefundService::class);
        $res = $svc->detail($merId, $id, $canAudit);
        if (empty($res['found'])) {
            $reason = (string)($res['reason'] ?? 'not_found');
            if ($reason === 'cross_tenant') {
                return V6Support::err(403, 'CROSS_TENANT_DENIED', '无权查看其他店铺的售后单', ['missing' => 'mer.scope']);
            }
            if ($reason === 'invalid') {
                return V6Support::err(400, 'PARAM_INVALID', '缺少售后单号', ['field' => 'after_sale_id']);
            }
            return V6Support::err(404, 'REFUND_NOT_FOUND', '售后单不存在', ['missing' => 'refund']);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }
}
