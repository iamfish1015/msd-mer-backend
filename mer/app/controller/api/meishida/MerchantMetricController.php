<?php
// +----------------------------------------------------------------------
// | 每食达二开：惠农 P1-2 履约指标公开接口（店铺页「履约表现」区块用）
// | 路由：GET /api/meishida/merchant/metric/:mer_id（公开，游客可读）
// | 口径：D-817 决策 #3-C —— 近 90 天；订单 ≥30 且经营 ≥3 月才展示准时率/售后率；
// |       未达标「新店·暂无履约数据」；服务年限始终下发；metric_version=v1。
// | 红线：只读聚合（带 10 分钟缓存），不返回资金/成本/保证金字段。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MerchantMetricRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantMetricController extends BaseController
{
    /**
     * @param int $mer_id
     * @return mixed
     */
    public function show($mer_id)
    {
        $merId = (int)$mer_id;
        if ($merId <= 0) return app('json')->fail('商户参数错误');
        return app('json')->success(
            app()->make(MerchantMetricRepository::class)->get($merId)
        );
    }
}
