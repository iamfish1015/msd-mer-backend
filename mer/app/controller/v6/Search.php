<?php
// +----------------------------------------------------------------------
// | 每食达 C2 · GET /v6/api/search（平台端全局搜索，只读）
// +----------------------------------------------------------------------
// | 路由：route/v6.php 需登录分组内加一行
// |       Route::get('search', 'v6.Search/index')->option(['_auth' => true]);
// |       **不要写 _perm**：权限按类型在服务层逐个判，写单一 _perm 会把「只有订单权限」的人整条 403。
// |
// | 契约（globalsearch/02-索引方案.md §5）：
// |   200 -> data{meta{q,side,mode,types,limit,took_ms,truncated,error,denied[]} + orders/products/merchants/buyers/applies}
// |   401 UNAUTHORIZED（中间件）/ 403 PERM_DENIED(missing)（5 类全无权限）/ 429 RATE_LIMITED(retry_after) / 404 NOT_FOUND（路由未部署）
// |   单类型失败不 500：该组 [] + 信封顶层 degraded[]
// |
// | 只读：不写库、不建表（一期不建索引表，DDL 只有订单表一个生成列，见 patch/sql）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6SearchService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Search extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 全局搜索。
     * 参数：q（必填，2~32 字）/ types（可选 csv，白名单 orders,products,merchants,buyers,applies）/ limit（可选 1~20，默认 5）
     */
    public function index()
    {
        $admin = (array)$this->request->adminInfo();
        $q = trim((string)$this->request->param('q', ''));
        $types = trim((string)$this->request->param('types', ''));
        $limit = (int)$this->request->param('limit', 5);

        /** @var V6SearchService $svc */
        $svc = app()->make(V6SearchService::class);
        $res = $svc->platform($admin, $q, $types, $limit);

        $http = (int)($res['http'] ?? 200);
        if ($http === 403) {
            /* 一个搜索类型都没有权限：明确 403，而不是 5 个空组（契约 §5.3 / §9） */
            return V6Support::permDenied((string)($res['missing'] ?? 'order.view'), '无权限查看搜索结果');
        }
        if ($http === 429) {
            return V6Support::err(
                429,
                'RATE_LIMITED',
                '搜索过于频繁，请稍后再试',
                ['retry_after' => (int)($res['retry_after'] ?? 10)]
            );
        }

        return V6Support::ok((array)($res['data'] ?? []), (array)($res['degraded'] ?? []));
    }
}
