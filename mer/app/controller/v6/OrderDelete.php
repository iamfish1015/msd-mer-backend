<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端订单删除接口
// +----------------------------------------------------------------------
// |   POST /v6/api/order/delete        单个删除（软删除）        _perm order.delete
// |   POST /v6/api/order/delete/batch  批量删除（≤20，逐条结果） _perm order.delete
// | 权限码由 V6PlatformAuthMiddleware 按路由 option['_perm'] 强制（缺码 403）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6OrderDeleteService;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class OrderDelete extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /v6/api/order/delete */
    public function del()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'order_id' => (int)$this->request->param('order_id', 0),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('order.delete', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6OrderDeleteService $svc */
            $svc = app()->make(V6OrderDeleteService::class);
            return ['data' => $svc->delete($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** POST /v6/api/order/delete/batch */
    public function batch()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'order_ids' => $this->idsParam(),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('order.delete.batch', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6OrderDeleteService $svc */
            $svc = app()->make(V6OrderDeleteService::class);
            return ['data' => $svc->deleteBatch($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** order_ids 参数：支持数组或 "1,2,3" 字符串 */
    private function idsParam(): array
    {
        $raw = $this->request->param('order_ids', []);
        if (!is_array($raw)) {
            $raw = array_filter(array_map('trim', explode(',', (string)$raw)), static function ($v) {
                return $v !== '';
            });
        }
        return array_values(array_map('intval', $raw));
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
