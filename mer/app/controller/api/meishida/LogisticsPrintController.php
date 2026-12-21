<?php
// +----------------------------------------------------------------------
// | 每食达 B3：打单（/api/meishida/order/print）与回单（/api/meishida/logistics/receipt）
// | OWNER: b3-be-flow-a (print) | b3-be-flow-b (receipt)
// | 路由：POST /api/meishida/order/print、POST /api/meishida/logistics/receipt
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsPrintService;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class LogisticsPrintController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 打单/补打（商户自打 / 平台仓代打；/api 入口：商户员工 order_write 或仓操作员）
     * 入参：{orderSns:[],template:'label_60x40',reprint:0|1,reprintReason?,qrVersion?:2,printerSn?}
     * 出参：{taskId,taskNo,printSource,cutoff,orders:[{orderSn,logisticsNo,logisticsStatus,qrContent,pieces:[...]}]}
     */
    public function print()
    {
        try {
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $payload = $this->request->param();
            $idemKey = trim((string)$this->request->header('x-idempotency-key', ''));
            if ($idemKey === '') $idemKey = trim((string)($payload['idempotencyKey'] ?? ''));
            $appVersion = trim((string)$this->request->header('x-app-version', ''));
            $clientIp = (string)$this->request->ip();
            $operatorHeader = trim((string)$this->request->header('x-operator-no', ''));
            if ($operatorHeader !== '') {
                // 平台仓代打/在仓打印：仓/平台操作员（X-Operator-No + X-Operator-Pin；print_source=warehouse）
                $op = $auth->operator(['warehouse', 'platform'], true);
                $actor = [
                    'merId' => 0,
                    'operator' => [
                        'operator_uid' => (int)($op['uid'] ?? 0),
                        'operator_role' => (string)$op['role'],
                        'print_source' => 'warehouse',
                        'operator_no' => (string)$op['operator_no'],
                        'operator_name' => (string)$op['name'],
                        'operator_org' => (string)$op['org'],
                        'client_ip' => $clientIp,
                        'app_version' => $appVersion,
                    ],
                ];
            } else {
                // 商户自打：商户员工（order_write；仅本商户订单）
                $uid = $auth->tokenUid();
                $merIdParam = (int)($payload['merId'] ?? ($payload['mer_id'] ?? 0));
                $staff = $auth->merchantStaff($uid, $merIdParam, 'order_write');
                $merId = (int)$staff['mer_id'];
                $merName = '';
                try {
                    $merName = (string)Db::name('merchant')->where('mer_id', $merId)->value('mer_name');
                } catch (\Throwable $e) {
                }
                $actor = [
                    'merId' => $merId,
                    'operator' => [
                        'operator_uid' => $uid,
                        'operator_role' => 'merchant',
                        'print_source' => 'merchant',
                        'operator_no' => 'u' . $uid,
                        'operator_name' => $merName !== '' ? $merName : ('商户#' . $merId),
                        'operator_org' => $merName,
                        'client_ip' => $clientIp,
                        'app_version' => $appVersion,
                    ],
                ];
            }
            $data = app()->make(LogisticsPrintService::class)->print($actor['merId'], $payload, $actor['operator'], $idemKey);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'order/print');
        }
    }

    /**
     * 回单/运单人工回填（仓/平台）
     * 入参：{orderSn,batchNo?,waybillNo,receiptImages:[],verifyStatus?:0|1|2,remark?}
     * 出参：{orderSn,waybillNo,waybillSource:'manual',receiptUploadedAt,receiptVerifyStatus}
     */
    public function receipt()
    {
        try {
            app()->make(\app\common\services\meishida\logistics\LogisticsConfigService::class)->requireEnabled();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            // 回单：仓操作员（warehouse）或平台操作员（platform）
            $op = $auth->operator(['warehouse', 'platform'], true);
            $operator = [
                'operator_uid' => (int)($op['uid'] ?? 0),
                'operator_role' => (string)($op['role'] ?? 'warehouse'),
                'operator_no' => (string)($op['operator_no'] ?? ''),
                'operator_name' => (string)($op['name'] ?? ''),
                'station_code' => (string)($op['station_code'] ?? ''),
            ];
            $data = app()->make(\app\common\services\meishida\logistics\LogisticsReceiptService::class)
                ->saveManual($this->request->param(), $operator);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'logistics/receipt');
        }
    }
}
