<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 建议接口（平台端）
// |   POST /v6/api/product/audit/ai-suggest   body: { product_id }
// |   GET  /v6/api/product/audit/ai-suggest/state  运维只读：开关/预算/版本快照（不调模型）
// +----------------------------------------------------------------------
// | 权限：路由 option['_perm'] = product.audit.view（中间件 fail-closed 拦截）
// | 铁律：只读 + 只建议；本控制器不写任何业务表、不改审核状态、不自动提交审核动作。
// | 失败语义：HTTP 200 + data.degraded=['ai.*']（AI 未启用/超预算/不可用），
// |           AI 结论字段为 null；缺项/风险/话术仍按真实字段给出（不是 AI 结论，不冒充）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\ai\V6AuditSuggestService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class ProductAuditAi extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 生成（或读缓存）一条商品审核 AI 建议 */
    public function aiSuggest()
    {
        $productId = (int)$this->request->param('product_id', 0);
        if ($productId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }

        /** @var V6AuditSuggestService $svc */
        $svc = app()->make(V6AuditSuggestService::class);
        $res = $svc->suggest($productId, $this->ctx());

        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }

        return V6Support::ok($res, (array)($res['degraded'] ?? []));
    }

    /** 运维只读：AI 开关/预算/缓存/模型版本（不调模型，不消耗配额） */
    public function aiState()
    {
        /** @var V6AuditSuggestService $svc */
        $svc = app()->make(V6AuditSuggestService::class);
        $state = $svc->state();
        return V6Support::ok($state, []);
    }

    /** 平台操作人上下文（中间件已注入 adminInfo/adminId 宏） */
    private function ctx(): array
    {
        $admin = [];
        try {
            if ($this->request->hasMacro('adminInfo')) {
                $admin = (array)$this->request->adminInfo();
            }
        } catch (\Throwable $e) {
        }
        $adminId = 0;
        try {
            if ($this->request->hasMacro('adminId')) {
                $adminId = (int)$this->request->adminId();
            }
        } catch (\Throwable $e) {
        }
        if ($adminId <= 0) {
            $adminId = (int)($admin['admin_id'] ?? 0);
        }
        $role = 'platform_admin';
        if (!empty($admin['roles'])) {
            $role = 'platform_role_' . (string)$admin['roles'];
        } elseif (!empty($admin['level'])) {
            $role = 'platform_level_' . (string)$admin['level'];
        }
        return [
            'admin_id' => $adminId,
            'admin_account' => (string)($admin['account'] ?? ''),
            'role' => $role,
            'request_id' => (string)($this->request->header('x-request-id', '') ?: ''),
        ];
    }
}
