<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13 · 配送员打卡 `/api` 薄别名（路线 B，老板已批准）
// | 背景：小程序只有 user token，无法直连 /mer（商户 token）。
// | 口径：token.uid → eb_meishida_ops_staff.uid（approved + status=1 + staff_type=courier）
// |       mer_id 由 order_id / order_sn 反查订单得到，**不接受入参 mer_id**；跨商户校验仍由
// |       LogisticsCheckinService::assertOrderAccess 统一执行（本控制器不做放行）。
// | 边界：仅支持「按单打卡」；批次级上报（batch_id）仍走 /mer，不在此开口子（防跨商户越权）。
// | 返回：统一 LogisticsResponse（HTTP 恒 200，业务状态在 body.status）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsCheckinService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class LogisticsNodeController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /api/meishida/logistics/node/report */
    public function report()
    {
        try {
            $identity = $this->identity();
            $data = app()->make(LogisticsCheckinService::class)->report($identity, $this->request->param());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'api/logistics/node/report');
        }
    }

    /** GET /api/meishida/logistics/node/progress?order_id= | order_sn= */
    public function progress()
    {
        try {
            $identity = $this->identity();
            $data = app()->make(LogisticsCheckinService::class)->progress($identity, $this->request->param());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'api/logistics/node/progress');
        }
    }

    /** GET /api/meishida/logistics/node/steps */
    public function steps()
    {
        try {
            $this->identity();
            return LogisticsResponse::ok(['steps' => LogisticsCheckinService::steps()]);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'api/logistics/node/steps');
        }
    }

    /**
     * 骑手身份：只认 token uid 绑定的配送员档案；mer_id 由订单反查
     * @return array ['role'=>'courier','mer_id'=>int,'merchant_admin_id'=>0,'uid'=>int,'staff'=>array]
     */
    private function identity(): array
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '登录态无效，请重新登录');
        }
        $staff = Db::name('meishida_ops_staff')->where('uid', $uid)->where('is_del', 0)->find();
        if (!is_array($staff)) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '当前账号未绑定配送员档案，请先在平台「配送员管理」建档并绑定微信');
        }
        $orderId = (int)$this->request->param('order_id', 0);
        $orderSn = trim((string)$this->request->param('order_sn', ''));
        if ($orderId <= 0 && $orderSn === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 order_id / order_sn（小程序打卡仅支持按单上报）', ['field' => 'order_id']);
        }
        $q = Db::name('store_order')->field('order_id,mer_id');
        if ($orderId > 0) {
            $q->where('order_id', $orderId);
        } else {
            $q->where('order_sn', $orderSn);
        }
        $order = $q->find();
        if (!is_array($order)) {
            throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        $merId = (int)($order['mer_id'] ?? 0);
        if ($merId <= 0) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '订单归属品牌无效，无法打卡');
        }
        return [
            'role' => 'courier',
            'mer_id' => $merId,
            'merchant_admin_id' => 0,
            'uid' => $uid,
            'staff' => $staff,
        ];
    }
}
