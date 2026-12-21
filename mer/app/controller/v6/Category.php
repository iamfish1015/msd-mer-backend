<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 商品分类控制器
// |   GET  /v6/api/product/category/list      _perm product.manage.view
// |   POST /v6/api/product/category/save      _perm product.manage.edit
// |   POST /v6/api/product/category/delete    _perm product.manage.edit
// | W2-1（2026-12-19 分类软删与回收站）新增：
// |   GET  /v6/api/product/category/recycle/list    回收站列表   _perm product.manage.view
// |   POST /v6/api/product/category/recycle/restore 恢复(单个/批量) _perm product.manage.edit
// |   POST /v6/api/product/category/recycle/purge   彻底删除     _perm product.manage.purge（红线·仅超管）
// | 说明：控制器只做取参/收敛白名单/调 service/统一信封；规则与写保障在 V6CategoryService。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6CategoryService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Category extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/product/category/list */
    public function lst()
    {
        $params = [
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'mer_id' => (int)$this->request->param('mer_id', V6CategoryService::PLATFORM_MER_ID),
            'is_show' => $this->request->param('is_show', ''),
            'pid' => $this->request->param('pid', ''),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        $res = $svc->lst($params);
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }

    /** POST /v6/api/product/category/save */
    public function save()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'cate_id' => (int)$this->request->param('cate_id', 0),
            'cate_name' => trim((string)$this->request->param('cate_name', '')),
            'pid' => (int)$this->request->param('pid', 0),
            'sort' => (int)$this->request->param('sort', 0),
            'is_show' => $this->request->param('is_show', null),
            'mer_id' => (int)$this->request->param('mer_id', V6CategoryService::PLATFORM_MER_ID),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        return $this->envelope($svc->save($admin, $adminId, $params));
    }

    /** POST /v6/api/product/category/delete */
    public function delete()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'cate_id' => (int)$this->request->param('cate_id', 0),
            'reason' => trim((string)$this->request->param('reason', '')),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        return $this->envelope($svc->delete($admin, $adminId, $params));
    }

    /** GET /v6/api/product/category/recycle/list（回收站） */
    public function recycleLst()
    {
        $admin = (array)$this->request->adminInfo();
        $params = [
            'mer_id' => (int)$this->request->param('mer_id', V6CategoryService::PLATFORM_MER_ID),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'deleted_by' => (int)$this->request->param('deleted_by', 0),
            'start_time' => (string)$this->request->param('start_time', ''),
            'end_time' => (string)$this->request->param('end_time', ''),
            'page' => (int)$this->request->param('page', 1),
            'pageSize' => (int)$this->request->param('pageSize', 20),
            'sort' => (string)$this->request->param('sort', 'delete_time'),
            'order' => (string)$this->request->param('order', 'desc'),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        $res = $svc->recycleList($params, $admin);
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }

    /** POST /v6/api/product/category/recycle/restore（恢复，单个或批量 ≤20） */
    public function recycleRestore()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'cate_id' => (int)$this->request->param('cate_id', 0),
            'ids' => $this->normalizeIds($this->request->param('ids', [])),
            'restore_show' => (int)$this->request->param('restore_show', 0) === 1 ? 1 : 0,
            'note' => trim((string)$this->request->param('note', '')),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        return $this->envelope($svc->restore($admin, $adminId, $params));
    }

    /** POST /v6/api/product/category/recycle/purge（彻底删除：仅超管 · 红线） */
    public function recyclePurge()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'cate_id' => (int)$this->request->param('cate_id', 0),
            'ids' => $this->normalizeIds($this->request->param('ids', [])),
            'note' => trim((string)$this->request->param('note', '')),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        return $this->envelope($svc->purge($admin, $adminId, $params));
    }

    /** ids 归一：支持数组 / 逗号分隔字符串（超上限交给 service 统一 400） */
    private function normalizeIds($raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        return array_values(array_filter(array_map('intval', $raw), static function ($v) {
            return $v > 0;
        }));
    }

    /** 统一输出：body 已由 V6WriteSupport 落库；重放时补 replayed=true */
    private function envelope(array $res)
    {
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
