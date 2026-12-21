<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品接口
// |   GET /v6/api/product/list         商品库（成本/毛利/质量分/风险标签）
// |   GET /v6/api/product/audit/list   审核队列（等待时长降序）
// |   GET /v6/api/product/audit/category/tree 审核分类树（含子类件数，2026-12-21）
// |   GET /v6/api/product/audit/detail 完整商品详情（图集/SKU/档位价/合规/缺失项）
// +----------------------------------------------------------------------
// | 2026-12-20 商品列表 8 项参数 + 审核页状态维度（本包改动点，只增不删）：
// |   /product/list      + mer_name / min_price / max_price / stock_state / updated_within
// |                      + sort 白名单 + quality_score / audit_status / update_time（非法值 400）
// |   /product/audit/list + status（1 待审 / 3 已通过 / 2 已驳回 / 0 草稿 / all 全部；默认 1）
// |                      + mer_name / cate_code（含子类）/ date_from / date_to / date_field
// |                      + sort 白名单 + submit_time / audit_time / wait_hours（非法值 400）
// | 兼容红线：不传新参数时，取数与排序与改造前逐字一致（默认 sort/order 已按状态推导）。
// | 2026-12-21（分类筛选 + 在售口径 + 合计行，只增不删）：
// |   /product/list      + cate_ids / cate_codes（多值、含子类，with_children=0 可关）+ on_sale + with_sum
// |   /product/audit/list + cate_codes / cate_ids（多值、含子类）
// |   /product/audit/category/tree + 审核分类码树（scope=pending 默认，父类=自己+后代）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6ProductService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Product extends BaseController
{
    /** 排序白名单（防注入/防越权字段）——商品库：新增 3 个 ext 维度（2026-12-20） */
    private const SORT_WHITELIST = [
        'create_time', 'price', 'min_price', 'stock', 'sales', 'sort', 'product_id',
        // 2026-12-20 商品列表 8 项参数之「排序白名单扩展」：
        //   quality_score / audit_status / update_time 来自 eb_meishida_product_ext（LEFT JOIN e）
        'quality_score', 'audit_status', 'update_time',
    ];

    /**
     * 排序白名单——审核队列：submit_time / audit_time / wait_hours（2026-12-20）+ 兼容旧 create_time
     * 2026-12-21 新增 state：可过优先（三态不是 SQL 列，由 service 取全量 id 后内存排）
     */
    private const AUDIT_SORT_WHITELIST = ['create_time', 'submit_time', 'audit_time', 'wait_hours', 'product_id', 'state'];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);
        $sort = $this->strictSort(self::SORT_WHITELIST, 'create_time', 'desc');
        if ($sort['error'] !== null) {
            return V6Support::err($sort['error']['http'], $sort['error']['code'], $sort['error']['message'], $sort['error']['data']);
        }
        $params = $this->listParams($sort);
        $res = $svc->platformList($params);
        if (!empty($res['error'])) {
            $e = $res['error'];
            return V6Support::err((int)($e['http'] ?? 400), (string)($e['code'] ?? 'PARAM_INVALID'), (string)($e['message'] ?? '参数不合法'), $e['data'] ?? null);
        }
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }

    public function auditLst()
    {
        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);
        // 审核队列默认排序随 status 推导（已通过/已驳回按 audit_time 倒序；待审仍按等待时长降序）
        //   —— 前端传了 sort/order 就按白名单校验（非法值 400），不传就吃这里的默认值。
        $status = (string)$this->request->param('status', '');
        [$defaultSort, $defaultDir] = $this->defaultAuditSort($status);
        $sort = $this->strictSort(self::AUDIT_SORT_WHITELIST, $defaultSort, $defaultDir);
        if ($sort['error'] !== null) {
            return V6Support::err($sort['error']['http'], $sort['error']['code'], $sort['error']['message'], $sort['error']['data']);
        }
        $params = $this->listParams($sort);
        $params['risk'] = (string)$this->request->param('risk', '');
        // 审核页专用筛选项（2026-12-20）
        $params['status'] = $status;
        $params['mer_name'] = trim((string)$this->request->param('mer_name', ''));
        $params['cate_code'] = trim((string)$this->request->param('cate_code', ''));
        // 2026-12-21 分类多值 + 含子类（cate_code 单值保留兼容；cate_ids 走平台分类树）
        $params['cate_codes'] = trim((string)$this->request->param('cate_codes', ''));
        $params['cate_ids'] = trim((string)$this->request->param('cate_ids', ''));
        $params['cate_id'] = (int)$this->request->param('cate_id', 0);
        $params['with_children'] = $this->request->param('with_children', '');
        $params['date_from'] = trim((string)$this->request->param('date_from', ''));
        $params['date_to'] = trim((string)$this->request->param('date_to', ''));
        $params['date_field'] = (string)$this->request->param('date_field', '');
        // 2026-12-21 P0-3：三态筛选（approvable 可过 / reject 不可过 / confirm 需确认；空=不筛）
        //   非法值由 service 归一后返回 400 PARAM_INVALID（与其它筛选项同口径）
        $params['state'] = (string)$this->request->param('state', '');
        $res = $svc->auditList($params);
        if (!empty($res['error'])) {
            $e = $res['error'];
            return V6Support::err((int)($e['http'] ?? 400), (string)($e['code'] ?? 'PARAM_INVALID'), (string)($e['message'] ?? '参数不合法'), $e['data'] ?? null);
        }
        return V6Support::ok($res['data'], (array)$res['degraded']);
    }

    /**
     * GET /v6/api/product/audit/category/tree（2026-12-21 新增）
     * 审核台分类树：msd_cate_def 采购分类码树 + 含子类件数（父类 = 自己 + 全部后代）。
     *   scope=pending（默认，待审）/ approved / rejected / draft / all / on_sale
     *   与审核列表同一公共 where（关键词/商户/日期），保证「树上 N 件」=「点进去 total」。
     */
    public function auditCateTree()
    {
        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);
        $params = [
            'scope' => (string)$this->request->param('scope', 'pending'),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'mer_name' => trim((string)$this->request->param('mer_name', '')),
            'date_from' => trim((string)$this->request->param('date_from', '')),
            'date_to' => trim((string)$this->request->param('date_to', '')),
            'date_field' => (string)$this->request->param('date_field', ''),
        ];
        $res = $svc->auditCategoryTree($params);
        if (!empty($res['error'])) {
            $e = (array)$res['error'];
            return V6Support::err((int)($e['http'] ?? 400), (string)($e['code'] ?? 'PARAM_INVALID'), (string)($e['message'] ?? '参数不合法'), $e['data'] ?? null);
        }
        if ($res['data'] === null) {
            return V6Support::ok(null, (array)($res['degraded'] ?? []));
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []));
    }

    public function auditDetail()
    {
        $productId = (int)$this->request->param('product_id', 0);
        if ($productId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '缺少 product_id', ['field' => 'product_id']);
        }
        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);
        $res = $svc->auditDetail($productId);
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $productId]);
        }
        return V6Support::ok($res['data'], (array)($res['data']['degraded'] ?? []));
    }

    private function listParams(array $sort): array
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        return [
            'page' => [$page, $pageSize],
            'sort' => [$sort['field'], $sort['dir']],
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'cate_id' => (int)$this->request->param('cate_id', 0),
            // 2026-12-21 分类多值 + 含子类（商品库）：cate_ids 走 eb_store_category 树，cate_codes 走采购分类码树
            'cate_ids' => trim((string)$this->request->param('cate_ids', '')),
            'cate_codes' => trim((string)$this->request->param('cate_codes', '')),
            'with_children' => $this->request->param('with_children', ''),
            // 在售口径（老板 2026-12-21 拍板）：on_sale=1 = 审核通过 + 已上架 + 有库存
            'on_sale' => $this->request->param('on_sale', ''),
            // 合计行：默认 1（返回 summary）；with_sum=0 可关掉省一次聚合
            'with_sum' => $this->request->param('with_sum', '1'),
            'status' => $this->request->param('status', ''),
            // 审核态筛选（与 /product/audit/list 同源：0 草稿 / 1 待审 / 2 驳回 / 3 通过）
            // 兼容：status=0 等价 audit_status=1（待审）、status=-1 → 2（驳回）、status=-2 → 3 且非在售
            'audit_status' => $this->request->param('audit_status', ''),
            'is_show' => $this->request->param('is_show', ''),
            'missing_cost' => (int)$this->request->param('missing_cost', 0),
            // ===== 2026-12-20 商品列表 v2 筛选项（键名与前端 ProductList.vue / api/product.ts 完全一致）=====
            //   mer_name 字符串模糊；min_price/max_price 售价区间；stock_state in|low|out；updated_within d1|d7|d30|old
            'mer_name' => trim((string)$this->request->param('mer_name', '')),
            'min_price' => $this->request->param('min_price', ''),
            'max_price' => $this->request->param('max_price', ''),
            'stock_state' => trim((string)$this->request->param('stock_state', '')),
            'updated_within' => trim((string)$this->request->param('updated_within', '')),
        ];
    }

    /**
     * 严格排序解析：sort/order 非法一律 400（2026-12-20 契约要求；改造前是静默回落默认值）。
     * 未传（或空串）→ 默认值，保持旧调用行为不变。
     * 纯逻辑在 V6ProductService::resolveSort()（可单测/可演练），控制器只负责取参数。
     * @return array{field:string,dir:string,error:?array}
     */
    private function strictSort(array $whitelist, string $defaultField, string $defaultDir): array
    {
        return V6ProductService::resolveSort(
            $this->request->param('sort', null),
            $this->request->param('order', null),
            $whitelist,
            $defaultField,
            $defaultDir
        );
    }

    /**
     * 审核队列默认排序：已通过/已驳回 → audit_time desc（老板口径：不能按提交时间乱序）；
     * 待审 → create_time asc（= 等待时长降序，改造前行为）；草稿 → submit_time desc；全部 → create_time asc。
     * 只认单个状态：status=all 时按 create_time asc 给稳定次序，前端要按审核时间排就显式传 sort=audit_time。
     * @return array{0:string,1:string} [field, dir]
     */
    private function defaultAuditSort(string $status): array
    {
        $s = strtolower(trim($status));
        if ($s === '3' || $s === 'approved' || $s === 'passed') {
            return ['audit_time', 'desc'];
        }
        if ($s === '2' || $s === 'rejected' || $s === 'refused') {
            return ['audit_time', 'desc'];
        }
        if ($s === '0' || $s === 'draft') {
            return ['submit_time', 'desc'];
        }
        return ['create_time', 'asc'];
    }
}
