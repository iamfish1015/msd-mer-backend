<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品写接口（W1）
// |   POST /v6/api/product/audit/decide   单条审核通过/驳回   _perm product.audit.decide
// |   POST /v6/api/product/audit/batch    批量审核（≤10）      _perm product.audit.decide
// |   POST /v6/api/product/shelf          上/下架              _perm product.shelf
// +----------------------------------------------------------------------
// | 控制器只做：取身份 → 收敛参数白名单 → 调 service → 统一信封（含幂等重放）。
// | 权限码由 V6PlatformAuthMiddleware 按路由 option['_perm'] 强制（缺码 403 + missing）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6write\V6ProductWriteService;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class ProductWrite extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /v6/api/product/audit/decide */
    public function decide()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'product_id' => (int)$this->request->param('product_id', 0),
            'decision' => (string)$this->request->param('decision', ''),
            'reason' => trim((string)$this->request->param('reason', '')),
            'confirm_below_cost' => (int)$this->request->param('confirm_below_cost', 0),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run(V6WriteSupport::ST_AUDIT, 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductWriteService $svc */
            $svc = app()->make(V6ProductWriteService::class);
            return ['data' => $svc->decide($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** POST /v6/api/product/audit/batch */
    public function batch()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $rawIds = $this->request->param('ids', []);
        if (!is_array($rawIds)) {
            $rawIds = array_filter(array_map('trim', explode(',', (string)$rawIds)), static function ($v) {
                return $v !== '';
            });
        }
        $params = [
            'ids' => array_values(array_map('intval', $rawIds)),
            'decision' => (string)$this->request->param('decision', ''),
            'reason' => trim((string)$this->request->param('reason', '')),
            // 2026-12-21 P0-3：dry_run=1 只预检不写库（批量通过前先看「哪些能过/哪些不能过」）
            'dry_run' => (int)$this->request->param('dry_run', 0) === 1 ? 1 : 0,
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        // 只读预检必须绕开幂等执行器（V6WriteSupport::run 会写 meishida_v6_write_log），
        // 否则 dry_run 也算一次「写请求」：既污染幂等账本，又会被重放拦截。
        if (!empty($params['dry_run'])) {
            try {
                /** @var V6ProductWriteService $svc */
                $svc = app()->make(V6ProductWriteService::class);
                return V6Support::ok($svc->decideBatch($params, $admin, $adminId));
            } catch (V6WriteException $e) {
                return V6Support::err($e->getHttp(), $e->getErrorCode(), $e->getMessage(), $e->getData());
            }
        }

        $res = V6WriteSupport::run(V6WriteSupport::ST_AUDIT_BATCH, 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductWriteService $svc */
            $svc = app()->make(V6ProductWriteService::class);
            return ['data' => $svc->decideBatch($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** POST /v6/api/product/shelf */
    public function shelf()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'product_id' => (int)$this->request->param('product_id', 0),
            'is_show' => $this->request->param('is_show', null),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run(V6WriteSupport::ST_SHELF, 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductWriteService $svc */
            $svc = app()->make(V6ProductWriteService::class);
            return ['data' => $svc->shelf($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** 统一输出：body 已由 V6WriteSupport 落库；重放时补 replayed=true 便于前端提示 */
    private function envelope(array $res)
    {
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
