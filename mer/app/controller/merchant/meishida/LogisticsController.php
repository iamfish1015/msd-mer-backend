<?php
// +----------------------------------------------------------------------
// | 每食达 B3：PC 商家后台薄包装（/mer/meishida/logistics/*）
// | OWNER: b3-be-flow-a (orders/print) | b3-be-flow-b (trace)
// | 路由：GET  /mer/meishida/logistics/orders
// |       POST /mer/meishida/logistics/print
// |       GET  /mer/meishida/logistics/trace
// | 鉴权：MerchantTokenMiddleware（merId 从 token 取，禁止入参传 merId）+ MerchantAuthMiddleware
// | 说明：仅做身份注入，业务复用 /api 同一 Service/Repository；print_source=merchant。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsOrderService;
use app\common\services\meishida\logistics\LogisticsPrintService;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class LogisticsController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 本商户同城订单列表（mer_id 来自 token；支持 status/date/page/limit/keyword） */
    public function orders()
    {
        try {
            $merId = $this->tokenMerId();
            $data = app()->make(LogisticsOrderService::class)->orders($this->request->param(), [
                'mer_id' => $merId,
                'platform' => false,
                'mask_phone' => true,
            ]);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/orders');
        }
    }

    /** 商户打单/补打（print_source=merchant；仅本商户订单） */
    public function print()
    {
        try {
            $merId = $this->tokenMerId();
            $payload = $this->request->param();
            $idemKey = trim((string)$this->request->header('x-idempotency-key', ''));
            if ($idemKey === '') $idemKey = trim((string)($payload['idempotencyKey'] ?? ''));
            $appVersion = trim((string)$this->request->header('x-app-version', ''));
            $merAdminId = (int)$this->request->merAdminId();
            $merName = '';
            try {
                $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
            } catch (\Throwable $e) {
            }
            $operator = [
                'operator_uid' => $merAdminId > 0 ? $merAdminId : $merId,
                'operator_role' => 'merchant',
                'print_source' => 'merchant',
                'operator_no' => 'mer' . $merId,
                'operator_name' => $merName !== '' ? $merName : ('商户#' . $merId),
                'operator_org' => $merName,
                'client_ip' => (string)$this->request->ip(),
                'app_version' => $appVersion,
            ];
            // merId 仅从 MerchantToken 取；忽略/拒绝入参 merId（防越权）
            $data = app()->make(LogisticsPrintService::class)->print($merId, $payload, $operator, $idemKey);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/print');
        }
    }

    /** 本商户订单轨迹（不返回买家完整手机号；不返回回单照片/成本缺口；旧单回退 legacyTrack） */
    public function trace()
    {
        try {
            $merId = $this->tokenMerId();
            $orderSn = trim((string)$this->request->param('orderSn', $this->request->param('order_sn', '')));
            if ($orderSn === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn', ['field' => 'orderSn']);
            }
            $viewer = [
                'uid' => (int)$this->request->merAdminId(),
                'role' => 'merchant',
                'mer_id' => $merId,
                'mask_phone' => true,
                'can_see_receipt' => false,
                'can_see_settle' => false,
                'can_see_full_phone' => false,
            ];
            $data = app()->make(\app\common\repositories\meishida\LogisticsTraceRepository::class)->trace($orderSn, $viewer);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'mer/trace');
        }
    }

    /** /mer 商户身份：merId 仅从 MerchantToken 取（禁止入参传 merId） */
    private function tokenMerId(): int
    {
        /** @var LogisticsAuthService $auth */
        $auth = app()->make(LogisticsAuthService::class);
        $merId = $auth->merchantId();
        if ($merId <= 0) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '品牌身份无效，请重新登录');
        }
        return $merId;
    }
}
