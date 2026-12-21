<?php
// +----------------------------------------------------------------------
// | 每食达 B3：仓/网点履约操作（收货/分拣/批次/交接/导出）
// | OWNER: b3-be-flow-a (receive/sort/batchCreate/batchList/batchDetail) | b3-be-flow-b (handover/export)
// | 路由（/api）：
// |   POST /api/meishida/logistics/receive
// |   POST /api/meishida/logistics/sort
// |   POST /api/meishida/logistics/batch/create
// |   GET  /api/meishida/logistics/batch/list
// |   GET  /api/meishida/logistics/batch/detail
// |   POST /api/meishida/logistics/handover
// |   GET  /api/meishida/logistics/export
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\logistics\LogisticsWarehouseService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use crmeb\basic\BaseController;
use think\App;

class LogisticsWarehouseController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 冷库扫码收货：{qrContent,tempC,receivedQty,expectedQty?,photos:[],operatorNo?,receiveType?} */
    public function receive()
    {
        try {
            // 仓操作员（X-Operator-No + X-Operator-Pin；角色 warehouse）
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse'], true);
            $ctx = $this->opCtx();
            $data = app()->make(LogisticsWarehouseService::class)->receive($this->request->param(), $op, $ctx);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'receive');
        }
    }

    /** 分拣/复核：{qrContent,batchNo,containerCode,stationCode,qty,reviewerId?,photos?} */
    public function sort()
    {
        try {
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse'], true);
            $ctx = $this->opCtx();
            $data = app()->make(LogisticsWarehouseService::class)->sort($this->request->param(), $op, $ctx);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sort');
        }
    }

    /** 建批：{deliveryDate,session:'morning',stationCode,stationName,routeLine,tempZone,courier?,vehicle?} */
    public function batchCreate()
    {
        try {
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse'], true);
            $actor = [
                'role' => 'warehouse',
                'operator' => $op,
                'station_code' => (string)($op['station_code'] ?? ''),
            ];
            $data = app()->make(LogisticsWarehouseService::class)->batchCreate($this->request->param(), $actor);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'batch/create');
        }
    }

    /** 批次列表：date/session/status/page/limit */
    public function batchList()
    {
        try {
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse', 'platform'], true);
            $actor = [
                'role' => (string)$op['role'],
                'operator' => $op,
                'station_code' => (string)($op['station_code'] ?? ''),
            ];
            $data = app()->make(LogisticsWarehouseService::class)->batchList($this->request->param(), $actor);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'batch/list');
        }
    }

    /** 批次详情：?batchNo=PB... */
    public function batchDetail()
    {
        try {
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse', 'courier', 'platform'], true);
            $batchNo = trim((string)$this->request->param('batchNo', $this->request->param('batch_no', '')));
            if ($batchNo === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少批次号 batchNo');
            }
            $actor = [
                'role' => (string)$op['role'],
                'operator' => $op,
                'station_code' => (string)($op['station_code'] ?? ''),
            ];
            $data = app()->make(LogisticsWarehouseService::class)->batchDetail($batchNo, $actor);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'batch/detail');
        }
    }

    /**
     * 交邮政（flow-b）：{batchNo,qrContent?,tempC,expectedCount,actualCount,courier,courierPhone,vehicle,departAt?,handoverSlipNo?,photos:[]}
     * 角色：warehouse/platform 操作员（X-Operator-No + X-Operator-Pin；角色以操作员表为准）
     */
    public function handover()
    {
        try {
            app()->make(\app\common\services\meishida\logistics\LogisticsConfigService::class)->requireEnabled();
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse', 'platform'], true);
            $input = $this->request->param();
            $batchNo = trim((string)($input['batchNo'] ?? ($input['batch_no'] ?? '')));
            $data = app()->make(\app\common\services\meishida\logistics\LogisticsStateService::class)->onHandover($batchNo, [
                'input' => $input,
                'operator' => $op,
                'role' => (string)($op['role'] ?? 'warehouse'),
            ]);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'handover');
        }
    }

    /**
     * 邮政导出（flow-b）：date,session,batchNo?,format=xlsx|template
     * 角色：warehouse/platform 操作员；warehouse 仅本站批次。只读导出（enabled=0 仍允许历史对账导出）。
     */
    public function export()
    {
        try {
            $op = app()->make(LogisticsAuthService::class)->operator(['warehouse', 'platform']);
            $params = $this->request->param();
            $role = (string)($op['role'] ?? 'warehouse');
            if ($role === 'warehouse') $params['_station'] = (string)($op['station_code'] ?? '');
            $operator = [
                'operator_uid' => (int)($op['uid'] ?? 0),
                'operator_role' => $role,
                'operator_no' => (string)($op['operator_no'] ?? ''),
                'operator_name' => (string)($op['name'] ?? ''),
                'station_code' => (string)($op['station_code'] ?? ''),
            ];
            $data = app()->make(\app\common\services\meishida\logistics\PostalExportService::class)->export($params, $operator);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'export');
        }
    }

    /** 共用：幂等键 / 客户端版本 */
    private function opCtx(): array
    {
        $idemKey = trim((string)$this->request->header('x-idempotency-key', ''));
        $appVersion = trim((string)$this->request->header('x-app-version', ''));
        return ['idempotencyKey' => $idemKey, 'appVersion' => $appVersion];
    }
}
