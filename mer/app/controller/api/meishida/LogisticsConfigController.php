<?php
// +----------------------------------------------------------------------
// | 每食达 B3：履约配置/指南开关（公开/可选 token）
// | OWNER: b3-be-core
// | 路由：GET /api/meishida/logistics/config
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsConfigService;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;

class LogisticsConfigController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 履约开关/流程/截单/联系/售后窗口（实时读配置表；不返回密钥/内部成本/灰度名单）
     * 出参 data：{enabled,flow:{city,self,pickup},cutoff:{morning,noon,shift2Enabled},deadline:{morning,noon},
     *              contact:{phone},afterSale:{windowHours},guideVersion}
     */
    public function config()
    {
        try {
            /** @var LogisticsConfigService $config */
            $config = app()->make(LogisticsConfigService::class);
            return LogisticsResponse::ok($config->publicConfig());
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'logistics/config');
        }
    }
}
