<?php
// +----------------------------------------------------------------------
// | 每食达 B3：商户同城订单列表（小程序，商户员工）
// | OWNER: b3-be-flow-a
// | 路由：GET /api/meishida/logistics/merchant/orders
// | 鉴权：X-Token（UserToken）+ 商户员工（order_view 即可读；打单才需 order_write）
// | 出参：{count,list:[{orderSn,orderId,logisticsStatus,logisticsNode,receiverName,phoneMasked,address,
// |        pieceCount,payPostage,deliverySettlementFee,remark,latestAt,exceptionActive,printSource,...}]}
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsOrderService;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;

class LogisticsMerchantController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 商户订单列表（status/date/page/limit/keyword；仅本 mer_id；order_type=2/city=3） */
    public function orders()
    {
        try {
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $uid = $auth->tokenUid();
            $query = $this->request->param();
            $merIdParam = (int)($query['merId'] ?? ($query['mer_id'] ?? 0));
            $merId = $auth->merchantMerId($uid, $merIdParam, 'order_view');
            $data = app()->make(LogisticsOrderService::class)->orders($query, [
                'mer_id' => $merId,
                'platform' => false,
                'mask_phone' => true,
            ]);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'merchant/orders');
        }
    }
}
