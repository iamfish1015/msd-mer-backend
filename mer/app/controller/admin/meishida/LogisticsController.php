<?php
// +----------------------------------------------------------------------
// | 每食达 B3：PC 平台后台（/sys/meishida/logistics/*）
// | OWNER: b3-be-flow-a (orders, batches, batchDetail, batchCreate, batchStatus, print)
// |        / b3-be-flow-b (board, handover, export, receipt, trace)
// | 路由与权限（AdminTokenMiddleware + AdminAuthMiddleware；route name=权限码）：
// |   GET  board                   meishidaLogisticsBoardLst
// |   GET  orders                  meishidaLogisticsBoardLst
// |   GET  trace                   meishidaLogisticsBoardLst
// |   GET  batches                 meishidaLogisticsBatchLst
// |   GET  batch/:batchNo          meishidaLogisticsBatchLst
// |   POST batch/create            meishidaLogisticsBatchLst（平台代建；可选）
// |   POST batch/status            meishidaLogisticsHandover
// |   POST handover                meishidaLogisticsHandover
// |   GET  export                  meishidaLogisticsHandover
// |   POST print                   meishidaLogisticsPrint（平台仓代打；print_source=warehouse）
// |   POST receipt                 meishidaLogisticsPrint
// |   GET  exception/lst           meishidaLogisticsExceptionResolve（见 LogisticsExceptionController）
// |   POST exception/resolve       meishidaLogisticsExceptionResolve（见 LogisticsExceptionController）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsOrderService;
use app\common\services\meishida\logistics\LogisticsPrintService;
use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\logistics\LogisticsWarehouseService;
use crmeb\basic\BaseController;
use think\App;

class LogisticsController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 履约看板：date,station,merId → {summary:{waitPrint,...},waiting:[],batches:[],exceptions:[],overdueOrders:[]}（只读） */
    public function board()
    {
        try {
            $data = app()->make(\app\common\services\meishida\logistics\LogisticsBoardService::class)->board($this->request->param());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/board');
        }
    }

    /** 平台同城订单列表：merId/status/date/page/limit/keyword（出参加 merName） */
    public function orders()
    {
        try {
            $data = app()->make(LogisticsOrderService::class)->orders($this->request->param(), [
                'mer_id' => 0,
                'platform' => true,
                'mask_phone' => false,
            ]);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/orders');
        }
    }

    /** 批次列表：date/session/status/merId/station/page/limit */
    public function batches()
    {
        try {
            $data = app()->make(LogisticsWarehouseService::class)->batchList($this->request->param(), $this->platformActor());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/batches');
        }
    }

    /** 批次详情：/sys/meishida/logistics/batch/:batchNo（含成本/缺口内部口径） */
    public function batchDetail($batchNo = '')
    {
        try {
            $batchNo = trim((string)$batchNo);
            if ($batchNo === '') {
                $batchNo = trim((string)$this->request->param('batchNo', $this->request->param('batch_no', '')));
            }
            if ($batchNo === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少批次号 batchNo');
            }
            $data = app()->make(LogisticsWarehouseService::class)->batchDetail($batchNo, $this->platformActor());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/batchDetail');
        }
    }

    /** 平台代建批次（可选 P0）：{deliveryDate,session:'morning',stationCode,stationName,routeLine,tempZone,courier?,vehicle?} */
    public function batchCreate()
    {
        try {
            $data = app()->make(LogisticsWarehouseService::class)->batchCreate($this->request->param(), $this->platformActor());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/batchCreate');
        }
    }

    /** 批次状态推进/关闭：{batchNo,status:'delivering'|'done'|'exception',remark?} */
    public function batchStatus()
    {
        try {
            $data = app()->make(LogisticsWarehouseService::class)->batchStatus($this->request->param(), $this->platformActor());
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/batchStatus');
        }
    }

    /** 平台交邮政：{batchNo,qrContent?,tempC,expectedCount,actualCount,courier,courierPhone,vehicle,departAt?,handoverSlipNo?,photos:[]}（写操作日志；订单 0→1） */
    public function handover()
    {
        try {
            app()->make(\app\common\services\meishida\logistics\LogisticsConfigService::class)->requireEnabled();
            $admin = app()->make(LogisticsAuthService::class)->adminIdentity();
            $input = $this->request->param();
            $batchNo = trim((string)($input['batchNo'] ?? ($input['batch_no'] ?? '')));
            $data = app()->make(\app\common\services\meishida\logistics\LogisticsStateService::class)->onHandover($batchNo, [
                'input' => $input,
                'admin' => $admin,
                'role' => 'platform',
            ]);
            try {
                app()->make(\app\common\repositories\meishida\OperationLogRepository::class)->record(
                    (int)($admin['admin_id'] ?? 0),
                    (string)($admin['account'] ?? ''),
                    'logistics_handover',
                    'handover',
                    0,
                    '平台交邮政 batchNo=' . $batchNo . ' orders=' . (int)($data['orderCount'] ?? 0) . ' gap=' . (float)($data['gapTotal'] ?? 0) . ' alreadyDone=' . (!empty($data['alreadyDone']) ? '1' : '0'),
                    ['batchNo' => $batchNo, 'alreadyDone' => !empty($data['alreadyDone']), 'handoverTempC' => $data['handoverTempC'] ?? null]
                );
            } catch (\Throwable $e) {
            }
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/handover');
        }
    }

    /** 邮政导出：date,session,batchNo?,format=xlsx|template（写操作日志；文件 URL 1h 有效） */
    public function export()
    {
        try {
            $admin = app()->make(LogisticsAuthService::class)->adminIdentity();
            $params = $this->request->param();
            $operator = [
                'operator_uid' => (int)($admin['admin_id'] ?? 0),
                'operator_role' => 'platform',
                'operator_no' => (string)($admin['account'] ?? ''),
                'operator_name' => (string)($admin['account'] ?? '平台运营'),
                'account' => (string)($admin['account'] ?? ''),
            ];
            $data = app()->make(\app\common\services\meishida\logistics\PostalExportService::class)->export($params, $operator);
            try {
                app()->make(\app\common\repositories\meishida\OperationLogRepository::class)->record(
                    (int)($admin['admin_id'] ?? 0),
                    (string)($admin['account'] ?? ''),
                    'logistics_export',
                    'export',
                    0,
                    '导出邮政交接单 status=' . (string)($data['status'] ?? '') . ' file=' . (string)($data['fileName'] ?? '') . ' rows=' . (int)($data['rows'] ?? 0),
                    ['taskId' => $data['taskId'] ?? null, 'fileName' => $data['fileName'] ?? null, 'summary' => $data['summary'] ?? null]
                );
            } catch (\Throwable $e) {
            }
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/export');
        }
    }

    /** 平台仓代打：{orderSns:[],template,reprint,reprintReason?,qrVersion?,printerSn?}（print_source=warehouse；仅灰度商户/在仓订单） */
    public function print()
    {
        try {
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $admin = $auth->adminIdentity();
            $payload = $this->request->param();
            $idemKey = trim((string)$this->request->header('x-idempotency-key', ''));
            if ($idemKey === '') $idemKey = trim((string)($payload['idempotencyKey'] ?? ''));
            $appVersion = trim((string)$this->request->header('x-app-version', ''));
            $operator = [
                'operator_uid' => (int)($admin['admin_id'] ?? 0),
                'operator_role' => 'platform',
                'print_source' => 'warehouse',
                'operator_no' => (string)($admin['account'] ?? ''),
                'operator_name' => (string)($admin['account'] ?? '平台运营'),
                'operator_org' => '平台运营',
                'client_ip' => (string)$this->request->ip(),
                'app_version' => $appVersion,
            ];
            // 平台代打：merId=0（不限定单商户；逐单校验灰度商户 + print_fallback_enabled）
            $data = app()->make(LogisticsPrintService::class)->print(0, $payload, $operator, $idemKey);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/print');
        }
    }

    /** 平台回单/运单回填：{orderSn,batchNo?,waybillNo,receiptImages:[],verifyStatus?,remark?}（写操作日志） */
    public function receipt()
    {
        try {
            app()->make(\app\common\services\meishida\logistics\LogisticsConfigService::class)->requireEnabled();
            $admin = app()->make(LogisticsAuthService::class)->adminIdentity();
            $operator = [
                'operator_uid' => (int)($admin['admin_id'] ?? 0),
                'operator_role' => 'platform',
                'operator_no' => (string)($admin['account'] ?? ''),
                'operator_name' => (string)($admin['account'] ?? '平台运营'),
                'account' => (string)($admin['account'] ?? ''),
                'station_code' => '',
            ];
            $data = app()->make(\app\common\services\meishida\logistics\LogisticsReceiptService::class)
                ->saveManual($this->request->param(), $operator);
            try {
                app()->make(\app\common\repositories\meishida\OperationLogRepository::class)->record(
                    (int)($admin['admin_id'] ?? 0),
                    (string)($admin['account'] ?? ''),
                    'logistics_receipt',
                    'receipt',
                    0,
                    '平台回填回单 orderSn=' . (string)($data['orderSn'] ?? '') . ' waybillNo=' . (string)($data['waybillNo'] ?? '') . ' alreadyDone=' . (!empty($data['alreadyDone']) ? '1' : '0'),
                    ['orderSn' => $data['orderSn'] ?? null, 'waybillNo' => $data['waybillNo'] ?? null, 'receiptVerifyStatus' => $data['receiptVerifyStatus'] ?? null]
                );
            } catch (\Throwable $e) {
            }
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/receipt');
        }
    }

    /** 平台轨迹：?orderSn=...（不脱敏，内部排障，操作日志留痕） */
    public function trace()
    {
        try {
            $orderSn = trim((string)$this->request->param('orderSn', $this->request->param('order_sn', '')));
            if ($orderSn === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn', ['field' => 'orderSn']);
            }
            $viewer = [
                'uid' => 0,
                'role' => 'platform',
                'mer_id' => 0,
                'mask_phone' => false,
                'can_see_receipt' => true,
                'can_see_settle' => true,
                'can_see_full_phone' => true,
            ];
            $data = app()->make(\app\common\repositories\meishida\LogisticsTraceRepository::class)->trace($orderSn, $viewer);
            try {
                $admin = app()->make(LogisticsAuthService::class)->adminIdentity();
                app()->make(\app\common\repositories\meishida\OperationLogRepository::class)->record(
                    (int)($admin['admin_id'] ?? 0),
                    (string)($admin['account'] ?? ''),
                    'logistics_trace',
                    'view',
                    0,
                    '平台查看履约轨迹 orderSn=' . $orderSn,
                    ['orderSn' => $orderSn, 'legacy' => !empty($data['legacy'])]
                );
            } catch (\Throwable $e) {
            }
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/trace');
        }
    }

    /** /sys 平台运营身份（admin_id/account 留痕；权限由 AdminToken + AdminAuthMiddleware 的 _auth 控制） */
    private function platformActor(): array
    {
        /** @var LogisticsAuthService $auth */
        $auth = app()->make(LogisticsAuthService::class);
        $admin = $auth->adminIdentity();
        return [
            'role' => 'platform',
            'admin' => $admin,
            'uid' => (int)($admin['admin_id'] ?? 0),
            'no' => (string)($admin['account'] ?? ''),
            'name' => (string)($admin['account'] ?? '平台运营'),
            'station_code' => '',
        ];
    }
}
