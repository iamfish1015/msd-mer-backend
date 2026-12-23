<?php
// +----------------------------------------------------------------------
// | 每食达：C 端「品牌榜」接口（2026-12-23）
// | 路由：GET /api/meishida/brand/rank?tab=overall|hot|new&limit=20（公开，游客可读）
// | 数据源：只读 eb_meishida_brand_rank 缓存（每小时由 msd:brand-rank 刷新）；
// |         缓存空 / 建表 SQL 未执行 → 回退实时算一遍（响应 cached=false，慢但能用）。
// | 红线：本接口不做实时聚合以外的写操作；商户对外一律称「品牌」。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\BrandRankService;
use crmeb\basic\BaseController;
use think\App;

class BrandRankController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 榜单列表。
     * tab 非法值按 overall（C 端不为拼错的参数报错）；limit 缺省 20、上限 50。
     * 归一化在服务层 statics 里做（HTTP 边界不信任任何类型：limit=abc / limit[]= 都不能 500）。
     */
    public function rank()
    {
        /** @var BrandRankService $svc */
        $svc = app()->make(BrandRankService::class);

        return app('json')->success($svc->rank(
            BrandRankService::normalizeTab($this->request->param('tab', 'overall')),
            BrandRankService::normalizeLimit($this->request->param('limit', BrandRankService::DEFAULT_LIMIT))
        ));
    }
}
