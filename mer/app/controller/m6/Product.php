<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · GET /m6/api/product/list（本店商品，成本/毛利按权限码裁剪）
// +----------------------------------------------------------------------
// | 权限码：product.view（路由声明）
// | 成本可见性：product.cost.view（店主常开；员工缺码 → cost/gross_profit=null + degraded）
// | 2026-12-21（只增不删）：
// |   /m6/api/product/list      + cate_ids / cate_codes（多值、含子类）+ on_sale + with_sum（合计行）
// |   /m6/api/product/category/list  分类树 + 本店件数（含子类；父类 = 自己 + 全部后代）
// | 2026-12-23 B1：接统一筛选/排序入参（同一份 ListFilter 口径）
// |   name_like / status[] / audit_status[] / price_min|max / stock_min|max /
// |   updated_from|to / cate_id|cate_ids / sort+order；响应带 filter_applied / filter_ignored
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\meishida\ListFilter;
use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6ProductService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Product extends BaseController
{
    /** 排序白名单：请求值 => 库列名（右值只来自这里；带 p. 前缀由服务统一拼） */
    private const SORT_MAP = [
        'create_time' => 'create_time',
        'createdAt' => 'create_time',
        'price' => 'price',
        'min_price' => 'min_price',
        'salePrice' => 'min_price',
        'stock' => 'stock',
        'sales' => 'sales',
        'sort' => 'sort',
        'product_id' => 'product_id',
        // 2026-12-30：商品名称首字母（拼音）排序（表达式在 V6ProductService::NAME_SORT_SQL）
        'name' => 'name', 'store_name' => 'name',
        // 2026-12-27 老板确认加白：供货价 / 商户毛利（排序表达式在 V6ProductService::merchantList：缺值恒排最后，需 product.cost.view）
        'cost' => 'cost',
        'gross' => 'gross',
        'gross_profit' => 'gross',
        // 2026-12-27 老板追加：金额/比例类列全给正倒序（平台分润 / 分润对象 / 商户毛利率；表达式在 V6ProductService::merchantList）
        'platform_fee' => 'platform_fee', 'platformFee' => 'platform_fee',
        'line_fee' => 'line_fee', 'lineFee' => 'line_fee',
        'gross_rate' => 'gross_rate', 'grossRate' => 'gross_rate',
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $ctx = (array)$this->request->v6Merchant();
        /** @var V6MerchantContextService $ctxSvc */
        $ctxSvc = app()->make(V6MerchantContextService::class);
        $canViewCost = $ctxSvc->can($ctx, 'product.cost.view');
        // 显式索取成本/毛利（with=cost）：必须持有 product.cost.view，否则 403 带 missing
        // —— 这是「敏感字段级 fail-closed」入口，供前端「查看成本」按钮使用
        $withCost = (int)$this->request->param('with_cost', 0) === 1 || (string)$this->request->param('with', '') === 'cost';
        if ($withCost && !$canViewCost) {
            return V6Support::permDenied('product.cost.view', '无权限访问（需要权限码：product.cost.view）');
        }
        if ($withCost) {
            $canViewCost = true;
        }

        [$page, $pageSize] = V6Support::pageParams($this->request);

        $lf = new ListFilter((array)$this->request->param());

        $sort = $lf->sort(self::SORT_MAP, 'create_time', 'desc');
        if ($sort['error'] !== null) {
            $e = $sort['error'];
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        $nameLike = $lf->text('name_like');
        $priceMin = $lf->money('price_min');
        $priceMax = $lf->money('price_max');
        $lf->rangeOk('price', $priceMin, $priceMax);
        $stockMin = $lf->num('stock_min');
        $stockMax = $lf->num('stock_max');
        $lf->rangeOk('stock', $stockMin, $stockMax);

        $upFrom = $lf->dateFrom('updated_from');
        $upTo = $lf->dateTo('updated_to');
        $lf->dateRangeOk('updated', $upFrom, $upTo);

        // 2026-12-27 评审修复：单值 status（含 -2 已下架 / 1 在售）按单值透传给服务走统一口径；
        // 只有多选（status[] 数组或逗号串）才按 status_list 处理（此前单值被当多选，-2 被过滤丢弃 → 已下架=全部）
        $statusRawParam = $this->request->param('status', '');
        $statusScalar = '';
        $statusList = [];
        if (is_array($statusRawParam) || strpos((string)$statusRawParam, ',') !== false) {
            $statusList = $lf->ints('status');
        } else {
            $statusScalar = trim((string)$statusRawParam);
            if ($statusScalar !== '' && !preg_match('/^-?\d{1,12}$/', $statusScalar)) {
                $lf->ints('status');
            }
        }
        // audit_status 老口径同时认页签词（draft/pending/rejected/passed）；只有纯数字/逗号串才按多选解析，
        // 否则原样透传给服务里的 mapAuditStatus（不在这里 400，避免把已上线的审核态页签打坏）
        $auditRaw = trim((string)$this->request->param('audit_status', ''));
        $auditList = ($auditRaw !== '' && preg_match('/^-?\d+(,-?\d+)*$/', $auditRaw)) ? $lf->ints('audit_status') : [];
        $cateIds = $lf->ints('cate_ids');

        if (($e = $lf->firstError()) !== null) {
            return V6Support::err((int)$e['http'], (string)$e['code'], (string)$e['message'], $e['data']);
        }

        // 老参数 keyword / cate_id / cate_ids / cate_codes 全部保留（新参数优先）
        $cateId = (int)$this->request->param('cate_id', 0);

        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort['field'], $sort['dir']],
            'keyword' => $nameLike !== null ? $nameLike : trim((string)$this->request->param('keyword', '')),
            'cate_id' => $cateId,
            // 分类多值 + 含子类（与平台商品库同款参数名）
            'cate_ids' => $cateIds ? implode(',', $cateIds) : trim((string)$this->request->param('cate_ids', '')),
            'cate_codes' => trim((string)$this->request->param('cate_codes', '')),
            'with_children' => $this->request->param('with_children', ''),
            // 在售口径（老板 2026-12-21 拍板）：on_sale=1 = 审核通过 + 已上架 + 有库存
            'on_sale' => $this->request->param('on_sale', ''),
            'with_sum' => $this->request->param('with_sum', '1'),
            // 单值 status 只在没传 status[] 时生效（老语义保留）
            'status' => $statusList ? '' : $statusScalar,
            'status_list' => $statusList,
            'is_show' => $this->request->param('is_show', ''),
            'missing_cost' => (int)$this->request->param('missing_cost', 0),
            // 审核状态筛选（2026-12-19 修复：此前该参数被忽略，审核状态页筛不出数据）
            //   接受 0/1/2/3 与页签名 draft/pending/rejected/passed，非法值 400
            'audit_status' => $auditList ? '' : $auditRaw,
            'audit_status_list' => $auditList,
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'stock_min' => $stockMin,
            'stock_max' => $stockMax,
            'updated_from' => $upFrom,
            'updated_to' => $upTo,
        ];

        /** @var V6ProductService $svc */
        $svc = app()->make(V6ProductService::class);
        $res = $svc->merchantList($merId, $params, $canViewCost);
        if (!empty($res['error'])) {
            $e = (array)$res['error'];
            return V6Support::err(
                (int)($e['http'] ?? 400),
                (string)($e['code'] ?? 'PARAM_INVALID'),
                (string)($e['message'] ?? '参数错误'),
                $e['data'] ?? null
            );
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
     * GET /m6/api/product/category/list（2026-12-21 新增）
     * 商户端 PC 商品列表的「分类树筛选」：平台分类树（商品 cate_id 的真源）+ 本店件数（含子类）。
     *   with_count=1（默认）/ 0；scope=all|on_sale|pending|draft|rejected|approved（与页签同源）。
     *   mer_id 只从 token 取，绝不接受前端传（越权红线）。
     */
    public function cateTree()
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $withCount = $this->request->param('with_count', '1');
        $withCount = !in_array(strtolower(trim((string)$withCount)), ['0', 'false', 'no', 'off'], true);
        [$scope, $scopeErr] = \app\common\services\v6\V6CategoryFilter::normalizeScope($this->request->param('scope', ''), 'all');
        if ($scopeErr !== null) {
            return V6Support::err((int)$scopeErr['http'], (string)$scopeErr['code'], (string)$scopeErr['message'], $scopeErr['data'] ?? null);
        }
        try {
            $res = \app\common\services\v6\V6CategoryFilter::platformTree([
                'mer_id' => 0,          // 商品挂在平台分类树上（cate_id 真源）
                'count_mer_id' => $merId, // 件数只算本店
                'scope' => $scope,
                'with_count' => $withCount,
                // 2026-12-27 评审修复：商户商品列表分类筛选只下发启用分类（is_show=1），旧隐藏类目不再出现
                'is_show' => 1,
            ]);
        } catch (\Throwable $e) {
            return V6Support::ok(null, ['product.category.tree.unavailable']);
        }
        $res['caliber'] = \app\common\services\v6\V6ProductCaliber::lines();
        return V6Support::ok($res);
    }
}
