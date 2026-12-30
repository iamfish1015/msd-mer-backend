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

use app\common\services\meishida\ListFilter;
use app\common\services\v6\V6ProductService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Product extends BaseController
{
    /**
     * 排序白名单（防注入/防越权字段）——商品库：新增 3 个 ext 维度（2026-12-20）
     * 2026-12-22 B1：改成「请求值 => SQL 列」映射，兼容前端列 key（name/updatedAt/price/stock）。
     *   右值全部来自本常量，请求里给什么都不会直接进 order by。
     */
    private const SORT_MAP = [
        'create_time' => 'create_time', 'createdAt' => 'create_time', 'created_at' => 'create_time',
        'price' => 'price',
        'cost' => 'cost', // 2026-12-27：平台商品库供货价排序（缺值恒排最后）
        'min_price' => 'min_price', 'salePrice' => 'min_price',
        'stock' => 'stock',
        'sales' => 'sales',
        'sort' => 'sort',
        'product_id' => 'product_id',
        'quality_score' => 'quality_score', 'quality' => 'quality_score',
        'audit_status' => 'audit_status',
        'update_time' => 'update_time', 'updatedAt' => 'update_time',
        'name' => 'name', 'store_name' => 'name', // 2026-12-30：商品名称首字母（拼音）排序（表达式在 V6ProductService::NAME_SORT_SQL）
    ];

    /**
     * 排序白名单——审核队列：submit_time / audit_time / wait_hours（2026-12-20）+ 兼容旧 create_time
     * 2026-12-21 新增 state：可过优先（三态不是 SQL 列，由 service 取全量 id 后内存排）
     * 2026-12-22 B1：同样改成映射，收前端列 key（submittedAt / auditAt / waitHours）。
     */
    private const AUDIT_SORT_MAP = [
        'create_time' => 'create_time', 'createdAt' => 'create_time',
        'submit_time' => 'submit_time', 'submittedAt' => 'submit_time', 'submitAt' => 'submit_time',
        'audit_time' => 'audit_time', 'auditAt' => 'audit_time',
        'wait_hours' => 'wait_hours', 'waitHours' => 'wait_hours',
        'product_id' => 'product_id',
        'state' => 'state',
        'price' => 'price', 'quality' => 'quality_score', 'quality_score' => 'quality_score',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);

        // ===== 2026-12-22 B1：统一筛选/排序入参（契约 06-后端白名单说明.md §2）=====
        // 2026-12-23 B1：mer_id=0 在老调用里等于「不筛」（listParams 里是 !empty 判断）。
        //   这里在进 ListFilter 之前就把它摘掉：既不报错，也不会在 filter_applied 里假装生效。
        $src = (array)$this->request->param();
        if (isset($src['mer_id']) && is_string($src['mer_id']) && trim($src['mer_id']) === '0') {
            unset($src['mer_id']);
        }
        $lf = new ListFilter($src);
        $sort = $lf->sort(self::SORT_MAP, 'create_time', 'desc');
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $priceMin = $lf->money('price_min');
        $priceMax = $lf->money('price_max');
        $lf->rangeOk('price', $priceMin, $priceMax);
        $uFrom = $lf->dateFrom('updated_from');
        $uTo = $lf->dateTo('updated_to');
        $lf->dateRangeOk('updated', $uFrom, $uTo);
        $nameLike = $lf->text('name_like');
        $statusList = $lf->ints('status');

        // 2026-12-23 B1 · 商户筛选（平台商品库）：
        //   mer_id        精确匹配 p.mer_id（单值；多值/非整数 400）
        //   mer_name_like 商户名模糊 —— Service 先查 eb_merchant 拿 mer_id 集合再 whereIn 子查询，
        //                 不 JOIN 商户表（避免放大行数）；仍走 parameter binding，注入串只当值。
        //   老参数 mer_name（无后缀）继续由 listParams() 读，未传 mer_name_like 时照旧生效。
        $merIdList = $lf->ints('mer_id');
        $merId = $merIdList ? (int)$merIdList[0] : null;
        $rawMerNameLike = $this->request->param('mer_name_like', null);
        $merNameLike = is_array($rawMerNameLike) ? null : $lf->text('mer_name_like');

        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }
        if (count($merIdList) > 1) {
            return V6Support::err(400, 'PARAM_INVALID', 'mer_id 只能传单个品牌 ID（多选请用品牌名模糊 mer_name_like 或分次查询）', ['field' => 'mer_id']);
        }
        if ($merId !== null && $merId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', 'mer_id 需为正整数（品牌 ID ≥ 1）', ['field' => 'mer_id']);
        }
        if (is_array($rawMerNameLike)) {
            return V6Support::err(400, 'PARAM_INVALID', 'mer_name_like 只能传单个字符串', ['field' => 'mer_name_like']);
        }

        // 商品库状态是**互斥页签**（待审/驳回/在售/下架各自一套派生口径），不支持多选。
        // 与其静默只取第一个，不如显式 400 并说清——前端白名单里这一列按单值渲染。
        if (count($statusList) > 1) {
            return V6Support::err(400, 'PARAM_INVALID', '商品库状态为互斥页签，只能单选（status 传单值）', [
                'field' => 'status[]',
                'hint' => '多选请改用 audit_status 或按页签分别查看',
            ]);
        }

        $overrides = [];
        if ($nameLike !== null) {
            $overrides['keyword'] = $nameLike;
        }
        if ($priceMin !== null) {
            $overrides['min_price'] = $priceMin;
        }
        if ($priceMax !== null) {
            $overrides['max_price'] = $priceMax;
        }
        if ($uFrom !== null) {
            $overrides['updated_from'] = $uFrom;
        }
        if ($uTo !== null) {
            $overrides['updated_to'] = $uTo;
        }
        if ($statusList) {
            $overrides['status'] = (string)$statusList[0];
        }
        // 2026-12-23 B1：商户筛选两个入参（归一后的值覆盖 listParams 的原始读取）
        if ($merId !== null) {
            $overrides['mer_id'] = $merId;
        }
        if ($merNameLike !== null) {
            $overrides['mer_name_like'] = $merNameLike;
        }

        $params = $this->listParams($sort, $overrides);
        $res = $svc->platformList($params);
        if (!empty($res['error'])) {
            $e = $res['error'];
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

    public function auditLst()
    {
        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);

        // 审核队列默认排序随 status 推导（已通过/已驳回按 audit_time 倒序；待审仍按等待时长降序）
        //   —— 前端传了 sort/order 就按白名单校验（非法值 400），不传就吃这里的默认值。
        // 2026-12-23 B2：status 的「单值」与「多选」必须分开走，不能混一条通道：
        //   · 单值 status=1/2/3/all 是页面页签的真实写法，`all` 甚至不是整数，
        //     进 ints('status') 只会 400 →「全部」页签直接打不开；
        //   · 就算不 400，单值被塞进 status_list 后 Service 侧 f['status'] 变成 -1，
        //     连带丢掉：回显 status、待审三态计数 pass_summary、date_field 自动推导、
        //     tab_counts 口径（实测页签计数会塌成当前状态）。
        $rawStatusParam = $this->request->param('status', '');
        $statusIsMulti = is_array($rawStatusParam)
            || (is_string($rawStatusParam) && strpos($rawStatusParam, ',') !== false);
        $status = $statusIsMulti ? '' : (string)$rawStatusParam;
        [$defaultSort, $defaultDir] = $this->defaultAuditSort($status);

        // ===== 2026-12-22 B1：统一筛选/排序入参 =====
        // 2026-12-23 B1：mer_id=0 在老调用里等于「不筛」（listParams 里是 !empty 判断）。
        //   进 ListFilter 之前先摘掉：既不报错，也不会在 filter_applied 里假装生效。
        $src = (array)$this->request->param();
        if (isset($src['mer_id']) && is_string($src['mer_id']) && trim($src['mer_id']) === '0') {
            unset($src['mer_id']);
        }
        $lf = new ListFilter($src);
        $sort = $lf->sort(self::AUDIT_SORT_MAP, $defaultSort, $defaultDir);
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $nameLike = $lf->text('name_like');
        // 多选状态（status[]=1,3 / status=1,3）才走 IN；单值原样交给 Service 归一
        $statusList = $statusIsMulti ? $lf->ints('status') : [];
        if (!$statusIsMulti && trim($status) !== '') {
            // 单值状态（含 all 这类非数字别名）由 Service 归一 → 在这里登记，避免 filter_ignored 误报
            $lf->markApplied('status', strtolower(trim($status)));
        }

        // ===== 2026-12-23 B2：审核页四个筛选项改由 ListFilter 统一校验 + 登记 =====
        //   以前是 param() 直读：值能过，但 filter_applied 里没有它们，filter_ignored 反而把
        //   date_from/date_to 报成「后端没接」——前端会弹「这几项筛选没生效」，实际是生效的。
        $merIdList = $lf->ints('mer_id');
        $merId = $merIdList ? (int)$merIdList[0] : null;
        $merName = $lf->text('mer_name');        // 商户名模糊；LIKE 通配转义在 Service::merIdsByName
        $cateCodeRaw = $lf->text('cate_code');   // 分类码；2–8 位数字校验在 V6CategoryFilter::parseCode
        $dFrom = $lf->dateFrom('date_from');
        $dTo = $lf->dateTo('date_to');
        $lf->dateRangeOk('date', $dFrom, $dTo);
        $dateFieldRaw = trim((string)$this->request->param('date_field', ''));
        if ($dateFieldRaw !== '') {
            $lf->markApplied('date_field', $dateFieldRaw); // 取值合法性由 Service 归一（非法 400）
        }
        if (count($merIdList) > 1) {
            return V6Support::err(400, 'PARAM_INVALID', 'mer_id 只能传单个品牌 ID（多选请用品牌名模糊 mer_name 或分次查询）', ['field' => 'mer_id']);
        }
        if ($merId !== null && $merId <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', 'mer_id 需为正整数（品牌 ID ≥ 1）', ['field' => 'mer_id']);
        }

        // 提交时间 / 审核时间两段区间（契约名 submitted_from/to、audit_from/to）
        $subFrom = $lf->dateFrom('submitted_from');
        $subTo = $lf->dateTo('submitted_to');
        $lf->dateRangeOk('submitted', $subFrom, $subTo);
        $audFrom = $lf->dateFrom('audit_from');
        $audTo = $lf->dateTo('audit_to');
        $lf->dateRangeOk('audit', $audFrom, $audTo);
        if ($audFrom !== null || $audTo !== null) {
            if ($subFrom !== null || $subTo !== null) {
                return V6Support::err(400, 'PARAM_INVALID', '提交时间与审核时间区间不能同时使用（date_field 只能一个值）', [
                    'field' => 'audit_from',
                ]);
            }
        }
        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $overrides = [];
        if ($nameLike !== null) {
            $overrides['keyword'] = $nameLike;
        }
        // 日期区间优先级：audit_from/to（审核时间）> submitted_from/to（提交时间）> date_from/date_to（契约名）
        if ($audFrom !== null || $audTo !== null) {
            $overrides['date_from'] = $audFrom;
            $overrides['date_to'] = $audTo;
            $overrides['date_field'] = 'audit_time';
        } elseif ($subFrom !== null || $subTo !== null) {
            $overrides['date_from'] = $subFrom;
            $overrides['date_to'] = $subTo;
            $overrides['date_field'] = 'submit_time';
        } elseif ($dFrom !== null || $dTo !== null) {
            $overrides['date_from'] = $dFrom;
            $overrides['date_to'] = $dTo;
        }
        if ($merId !== null) {
            $overrides['mer_id'] = $merId;
        }

        $params = $this->listParams($sort, $overrides);
        $params['risk'] = trim((string)$this->request->param('risk', ''));
        if ($params['risk'] !== '') {
            $lf->markApplied('risk', $params['risk']);
        }
        // 审核页专用筛选项（2026-12-20）
        $params['status'] = $status;
        $params['mer_name'] = $merName ?? '';
        $params['cate_code'] = $cateCodeRaw ?? '';
        // 2026-12-21 分类多值 + 含子类（cate_code 单值保留兼容；cate_ids 走平台分类树）
        $params['cate_codes'] = trim((string)$this->request->param('cate_codes', ''));
        $params['cate_ids'] = trim((string)$this->request->param('cate_ids', ''));
        $params['cate_id'] = (int)$this->request->param('cate_id', 0);
        $params['with_children'] = $this->request->param('with_children', '');
        if (!isset($overrides['date_from'])) {
            $params['date_from'] = '';
            $params['date_to'] = '';
        }
        if (!isset($overrides['date_field'])) {
            $params['date_field'] = $dateFieldRaw;
        }
        // 2026-12-21 P0-3：三态筛选（approvable 可过 / reject 不可过 / confirm 需确认；空=不筛）
        //   非法值由 service 归一后返回 400 PARAM_INVALID（与其它筛选项同口径）
        $params['state'] = trim((string)$this->request->param('state', ''));
        if ($params['state'] !== '') {
            $lf->markApplied('state', $params['state']);
        }
        // 2026-12-22 B1：状态多选（status[]=1,3）→ service 用 IN 过滤
        $params['status_list'] = $statusList;
        $res = $svc->auditList($params);
        if (!empty($res['error'])) {
            $e = $res['error'];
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

    /**
     * @param array $sort      ListFilter::sort() 的结果（已按白名单映射成 SQL 列）
     * @param array $overrides 2026-12-22 B1：契约入参（name_like / price_min·max / updated_from·to）归一后的覆盖值
     */
    private function listParams(array $sort, array $overrides = []): array
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $base = [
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
            // 2026-12-22 B1：契约名 updated_from / updated_to（显式区间，优先级高于 updated_within）
            'updated_from' => trim((string)$this->request->param('updated_from', '')),
            'updated_to' => trim((string)$this->request->param('updated_to', '')),
        ];
        return $overrides ? array_merge($base, $overrides) : $base;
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
