<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · GET /m6/api/product/list（本店商品，成本/毛利按权限码裁剪）
// +----------------------------------------------------------------------
// | 权限码：product.view（路由声明）
// | 成本可见性：product.cost.view（店主常开；员工缺码 → cost/gross_profit=null + degraded）
// | 2026-12-21（只增不删）：
// |   /m6/api/product/list      + cate_ids / cate_codes（多值、含子类）+ on_sale + with_sum（合计行）
// |   /m6/api/product/category/list  分类树 + 本店件数（含子类；父类 = 自己 + 全部后代）
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6MerchantContextService;
use app\common\services\v6\V6ProductService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Product extends BaseController
{
    private const SORT_WHITELIST = ['create_time', 'price', 'min_price', 'stock', 'sales', 'sort', 'product_id'];

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        $merId = (int)$this->request->merId();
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
        [$sort, $dir] = V6Support::sortField($this->request, self::SORT_WHITELIST, 'create_time', 'desc');
        $params = [
            'page' => [$page, $pageSize],
            'sort' => [$sort, $dir],
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'cate_id' => (int)$this->request->param('cate_id', 0),
            // 2026-12-21 分类多值 + 含子类（与平台商品库同款参数名）
            'cate_ids' => trim((string)$this->request->param('cate_ids', '')),
            'cate_codes' => trim((string)$this->request->param('cate_codes', '')),
            'with_children' => $this->request->param('with_children', ''),
            // 在售口径（老板 2026-12-21 拍板）：on_sale=1 = 审核通过 + 已上架 + 有库存
            'on_sale' => $this->request->param('on_sale', ''),
            'with_sum' => $this->request->param('with_sum', '1'),
            'status' => $this->request->param('status', ''),
            'is_show' => $this->request->param('is_show', ''),
            'missing_cost' => (int)$this->request->param('missing_cost', 0),
            // 审核状态筛选（2026-12-19 修复：此前该参数被忽略，审核状态页筛不出数据）
            //   接受 0/1/2/3 与页签名 draft/pending/rejected/passed，非法值 400
            'audit_status' => (string)$this->request->param('audit_status', ''),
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
        return V6Support::ok($res['data'], (array)$res['degraded']);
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
            ]);
        } catch (\Throwable $e) {
            return V6Support::ok(null, ['product.category.tree.unavailable']);
        }
        $res['caliber'] = \app\common\services\v6\V6ProductCaliber::lines();
        return V6Support::ok($res);
    }
}
