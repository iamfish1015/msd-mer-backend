<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「配送跟踪 / 配送设置」控制器（最后 2 个未接入页的 BFF）
// +----------------------------------------------------------------------
// | 路由（route/m6.php 认证组内，由 lead 合并 patch/route-append-m6delivery.txt）：
// |   GET  m6/api/delivery/track    _perm delivery.view   单笔跟踪（时间轴/配送员/冷链/异常）
// |   GET  m6/api/delivery/config   _perm delivery.config 配送设置（只读：平台规则+本店配置）
// |   POST m6/api/delivery/config/apply  ← 本批**不注册**（无申请表，见 05-风险与缺口.md）
// |
// | 铁律：
// |   - mer_id 只取 token（$this->request->merId()），不接受前端传 mer_id
// |   - 跨商户订单 → 403 TENANT_MISMATCH（missing=mer.scope），不泄漏对方订单明细
// |   - 未登录 401 / 无权限 403 PERM_DENIED{missing} 由 V6MerchantAuthMiddleware 统一处理
// |   - 缺数据 null + degraded[]，禁止 0 兜底
// |   - 复用平台已上线 service（V6FulfillTrackingService / V6FulfillConfigReadService），不改它们
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6MerchantDeliveryService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Delivery extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * GET /m6/api/delivery/track?order_id=|order_sn=
     * 商户看**自己店**的同城单：时间轴 + 配送员 + 冷链温度（可无）+ 异常记录
     */
    public function track()
    {
        $merId = (int)$this->request->merId();
        $ctx = (array)$this->request->v6Merchant();
        if ($merId <= 0 || empty($ctx['ok'])) {
            // 正常由中间件先拦 401；这里兜底 fail-closed
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $params = [
            'order_id' => (int)$this->request->param('order_id', 0),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
        ];
        /** @var V6MerchantDeliveryService $svc */
        $svc = app()->make(V6MerchantDeliveryService::class);
        try {
            $res = $svc->track($params, $merId);
        } catch (\Throwable $e) {
            return $this->internalError('m6/delivery/track', $e);
        }

        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        if (!empty($res['forbidden'])) {
            // 跨商户：订单存在但属于别的店（不返回对方订单的金额/地址/轨迹）
            return V6Support::err(403, 'TENANT_MISMATCH', '该订单不属于当前店铺，无权查看', [
                'missing' => 'mer.scope',
                'order_id' => $res['order']['order_id'] ?? null,
                'token_mer_id' => (int)$merId,
            ]);
        }
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '订单不存在或已删除', [
                'order_id' => $params['order_id'] > 0 ? $params['order_id'] : null,
                'order_sn' => $params['order_sn'] !== '' ? $params['order_sn'] : null,
            ]);
        }

        return V6Support::ok($res['data'] ?? null, (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    /** GET /m6/api/delivery/config —— 商户配送设置（只读：平台规则 + 本店配置） */
    public function config()
    {
        $merId = (int)$this->request->merId();
        $ctx = (array)$this->request->v6Merchant();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        /** @var V6MerchantDeliveryService $svc */
        $svc = app()->make(V6MerchantDeliveryService::class);
        try {
            $res = $svc->config($merId, $ctx);
        } catch (\Throwable $e) {
            return $this->internalError('m6/delivery/config', $e);
        }
        return V6Support::ok($res['data'] ?? null, (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    /**
     * POST /m6/api/delivery/config/apply —— 本批**不注册路由**（无申请表，且配送设置按老板口径只读）
     * 作用：若 lead 以后放开该路由，返回明确的 501，而不是 500/静默成功。
     */
    public function apply()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        return V6Support::err(501, 'NOT_IMPLEMENTED', '配送规则调整申请暂未开放：无申请表，且当前口径为「平台统一配置、商户只读」；如需申请请走平台运营', [
            'feature' => 'delivery.config.apply',
            'requires' => 'eb_meishida_delivery_apply（当前不存在）',
        ]);
    }

    private function internalError(string $where, \Throwable $e)
    {
        try {
            \think\facade\Log::error('[m6delivery] ' . $where . ' uncaught: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } catch (\Throwable $ignore) {
        }
        return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试或联系平台', ['where' => $where]);
    }
}
