<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台商品「安全删除」接口（2026-12-18 · 补 V6 删除缺口）
// +----------------------------------------------------------------------
// |   POST /v6/api/product/delete            单个删除（进回收站）      _perm product.manage.delete
// |   POST /v6/api/product/delete/batch      批量删除（≤20，逐条结果）  _perm product.manage.delete
// |   GET  /v6/api/product/delete/precheck   删除前预检（二次确认数据） _perm product.manage.view
// |   GET  /v6/api/product/recycle/list      回收站列表（删除人/时间/原因）_perm product.manage.delete
// |   POST /v6/api/product/recycle/restore   恢复（单个/批量 ≤20）      _perm product.manage.delete
// |   POST /v6/api/product/recycle/purge     彻底删除（仅超管 · 红线）  _perm product.manage.purge
// +----------------------------------------------------------------------
// | 控制器只做：取身份 → 收敛参数白名单 → 调 service → 统一信封（含幂等重放）。
// | 权限码由 V6PlatformAuthMiddleware 按路由 option['_perm'] 强制（缺码 403 + missing）；
// | 彻底删除再在 service 内做一次 isSuper 二次校验（红线双保险）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6ProductDeleteService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class ProductDelete extends BaseController
{
    /** 回收站排序白名单（防注入/防越权字段） */
    private const RECYCLE_SORT_WHITELIST = ['deleted_at', 'product_id', 'recycle_id', 'delete_count', 'mer_id'];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /v6/api/product/delete */
    public function del()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'product_id' => (int)$this->request->param('product_id', 0),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('product.delete', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductDeleteService $svc */
            $svc = app()->make(V6ProductDeleteService::class);
            return ['data' => $svc->delete($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** POST /v6/api/product/delete/batch */
    public function batch()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'ids' => $this->idsParam(),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('product.delete.batch', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductDeleteService $svc */
            $svc = app()->make(V6ProductDeleteService::class);
            return ['data' => $svc->deleteBatch($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** GET /v6/api/product/delete/precheck */
    public function precheck()
    {
        $admin = (array)$this->request->adminInfo();
        $params = [
            'product_id' => (int)$this->request->param('product_id', 0),
            'ids' => $this->idsParam(),
        ];
        /** @var V6ProductDeleteService $svc */
        $svc = app()->make(V6ProductDeleteService::class);
        $res = $svc->precheck($params, $admin);
        return V6Support::ok($res, [], []);
    }

    /** GET /v6/api/product/recycle/list */
    public function recycleLst()
    {
        $admin = (array)$this->request->adminInfo();
        [$page, $pageSize] = V6Support::pageParams($this->request);
        [$sort, $dir] = V6Support::sortField($this->request, self::RECYCLE_SORT_WHITELIST, 'deleted_at', 'desc');
        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort, $dir],
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'admin_id' => (int)$this->request->param('admin_id', 0),
            'batch_no' => trim((string)$this->request->param('batch_no', '')),
            'start_time' => trim((string)$this->request->param('start_time', '')),
            'end_time' => trim((string)$this->request->param('end_time', '')),
        ];
        /** @var V6ProductDeleteService $svc */
        $svc = app()->make(V6ProductDeleteService::class);
        $res = $svc->recycleList($params, $admin);
        return V6Support::ok($res['data'], [], []);
    }

    /** POST /v6/api/product/recycle/restore */
    public function recycleRestore()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'product_id' => (int)$this->request->param('product_id', 0),
            'ids' => $this->idsParam(),
            'note' => trim((string)$this->request->param('note', '')),
            'restore_show' => (int)$this->request->param('restore_show', 0),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('product.recycle.restore', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductDeleteService $svc */
            $svc = app()->make(V6ProductDeleteService::class);
            return ['data' => $svc->restore($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    /** POST /v6/api/product/recycle/purge（仅超管） */
    public function recyclePurge()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'product_id' => (int)$this->request->param('product_id', 0),
            'ids' => $this->idsParam(),
            'note' => trim((string)$this->request->param('note', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('product.recycle.purge', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6ProductDeleteService $svc */
            $svc = app()->make(V6ProductDeleteService::class);
            return ['data' => $svc->purge($params, $admin, $adminId)];
        });
        return $this->envelope($res);
    }

    // ==================================================================
    // 小工具
    // ==================================================================

    /** ids 参数：支持数组或 "1,2,3" 字符串（与 W1 批量审核同口径） */
    private function idsParam(): array
    {
        $raw = $this->request->param('ids', []);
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
