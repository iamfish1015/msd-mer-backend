<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 商品分类控制器
// |   GET  /v6/api/product/category/list      _perm product.manage.view
// |   GET  /v6/api/product/category/tree      _perm product.manage.view（2026-12-21 别名：树 + 含子类件数）
// |   POST /v6/api/product/category/save      _perm product.manage.edit
// |   POST /v6/api/product/category/delete    _perm product.manage.edit
// | W2-1（2026-12-19 分类软删与回收站）新增：
// |   GET  /v6/api/product/category/recycle/list    回收站列表   _perm product.manage.view
// |   POST /v6/api/product/category/recycle/restore 恢复(单个/批量) _perm product.manage.edit
// |   POST /v6/api/product/category/recycle/purge   彻底删除     _perm product.manage.purge（红线·仅超管）
// | 说明：控制器只做取参/收敛白名单/调 service/统一信封；规则与写保障在 V6CategoryService。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ListFilter;
use app\common\services\v6\V6CategoryFilter;
use app\common\services\v6\V6CategoryService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Category extends BaseController
{
    /** 排序白名单：请求值 => V6CategoryFilter::TREE_SORT 的 key（服务里再映射成库列名） */
    private const SORT_MAP = [
        'sort' => 'sort',
        'cate_id' => 'cate_id',
        'cateId' => 'cate_id',
        'id' => 'cate_id',
        'cate_name' => 'cate_name',
        'name' => 'cate_name',
        'is_show' => 'is_show',
        'status' => 'is_show',
        'level' => 'level',
        'create_time' => 'create_time',
        'createdAt' => 'create_time',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/product/category/list */
    public function lst()
    {
        // ===== 2026-12-23 B1：统一筛选/排序入参 =====
        $lf = new ListFilter((array)$this->request->param());

        $sort = $lf->sort(self::SORT_MAP, 'sort', 'asc');
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $nameLike = $lf->text('name_like');
        $statusList = $lf->ints('status');
        foreach ($statusList as $s) {
            if ($s !== 0 && $s !== 1) {
                return V6Support::err(400, 'PARAM_INVALID', 'status 仅支持 0（隐藏）/ 1（显示）', ['field' => 'status']);
            }
        }
        $cateIds = $lf->ints('cate_ids');
        $cateId = $lf->num('cate_id');

        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $params = [
            'keyword' => $nameLike !== null ? $nameLike : trim((string)$this->request->param('keyword', '')),
            'mer_id' => (int)$this->request->param('mer_id', V6CategoryService::PLATFORM_MER_ID),
            // 单值 is_show 只在没传 status[] 时生效
            'is_show' => $statusList ? '' : $this->request->param('is_show', ''),
            'is_show_in' => $statusList,
            'pid' => $this->request->param('pid', ''),
            'cate_ids' => $cateId !== null && $cateId > 0 ? array_merge([$cateId], $cateIds) : $cateIds,
            // 没传 sort 时不改默认次序（层级 → 排序号 → id）；传了走白名单列
            'sort_field' => $sort['requested'] === '' ? '' : $sort['field'],
            'sort_dir' => $sort['dir'],
            // 2026-12-21 分类树件数（老板口径：父类 = 自己 + 全部后代）：
            //   with_count=1（默认）返回 self_count/subtree_count/product_count(含子类)；
            //   scope=all|on_sale|pending|draft|rejected|approved 与列表页签同源；
            //   count_mer_id 可选：按某商户过滤件数（平台默认 0=全部商户）。
            'with_count' => $this->request->param('with_count', '1'),
            'scope' => (string)$this->request->param('scope', 'all'),
            'count_mer_id' => (int)$this->request->param('count_mer_id', 0),
        ];
        /** @var V6CategoryService $svc */
        $svc = app()->make(V6CategoryService::class);
        $res = $svc->lst($params);
        if (!empty($res['error'])) {
            $e = (array)$res['error'];
            return V6Support::err((int)($e['http'] ?? 400), (string)($e['code'] ?? 'PARAM_INVALID'), (string)($e['message'] ?? '参数不合法'), $e['data'] ?? null);
        }
        $data = $res['data'];
        if (is_array($data)) {
            $meta = $lf->meta();
            $data['filter_applied'] = $meta['filter_applied'];
            $data['filter_ignored'] = $meta['filter_ignored'];
        }
        return V6Support::ok($data, (array)$res['degraded']);
    }

    /**
     * GET /v6/api/product/category/tree
     * 2026-12-21 新增：与 /product/category/list 同一份实现（list+tree+含子类件数+待归类）。
     * 单独开一个路径是为了与前端契约「分类树」对齐；两个路径返回体完全一致，前端用哪个都行。
     */
    public function tree()
    {
        // 2026-12-24：平台商品列表「全部分类」要 v3 树；走已有路由（_perm product.manage.view），不改路由文件。
        //   taxonomy=v3 → msd_cate_def 15 个一级 + 各自二级 + 未删商品数；不带该参数时与改造前逐字一致（旧平台分类树）。
        if ((string)$this->request->param('taxonomy', '') === 'v3') {
            return $this->cateV3Tree();
        }
        return $this->lst();
    }

    /**
     * GET /v6/api/product/category/tree?taxonomy=v3（2026-12-24 新增）
     * 平台商品列表分类筛选树（商品库 v3 分类）：只读，无写库。
     * 权限沿用 tree 路由的 _auth + _perm product.manage.view（平台商品库查看权限）。
     */
    public function cateV3Tree()
    {
        return V6Support::ok(V6CategoryFilter::platformCodeTree(), []);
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
