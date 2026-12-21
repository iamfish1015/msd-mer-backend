<?php
// +----------------------------------------------------------------------
// | 每食达二开：评分/评价展示开关状态接口（2026-12-14）
// | 路由：GET /api/meishida/rating/status（公开，游客可读；不挂 UserTokenMiddleware）
// | 返回：{"status":200,"message":"success","data":{"enabled":0|1}}
// |   enabled=1 → 展示评分/评价（旧行为）；enabled=0 → 隐藏（缺省/异常也返回 0，fail-safe）
// | 用途：小程序 1.0.266 条件隐藏评价 Tab/区、待评价入口、供应履约评分等结构位；
// |       评分数字/星级/好评率由后端各接口按同一开关置空，前后端同源。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\RatingVisibilityService;
use crmeb\basic\BaseController;
use think\App;

class RatingController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function status()
    {
        return app('json')->success([
            'enabled' => RatingVisibilityService::enabled() ? 1 : 0,
        ]);
    }
}
