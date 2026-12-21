<?php
// +----------------------------------------------------------------------
// | 每食达 B3：平台异常工作台（/sys/meishida/logistics/exception/*）
// | OWNER: b3-be-flow-b
// | 路由：GET  /sys/meishida/logistics/exception/lst     （_auth: meishidaLogisticsExceptionResolve）
// |       POST /sys/meishida/logistics/exception/resolve （_auth: meishidaLogisticsExceptionResolve）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\LogisticsExceptionRepository;
use app\common\repositories\meishida\OperationLogRepository;
use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsConfigService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\logistics\LogisticsStateService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class LogisticsExceptionController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 平台异常列表：merId/batchNo/type/status/date/orderSn/keyword/page/limit */
    public function lst()
    {
        try {
            $input = $this->request->param();
            [$page, $limit] = $this->getPage();
            /** @var LogisticsExceptionRepository $repo */
            $repo = app()->make(LogisticsExceptionRepository::class);
            $where = [
                'status' => $input['status'] ?? '',
                'type' => $input['type'] ?? '',
                'date' => $input['date'] ?? '',
                'orderSn' => $input['orderSn'] ?? ($input['order_sn'] ?? ''),
                'batchNo' => $input['batchNo'] ?? ($input['batch_no'] ?? ''),
                'merId' => $input['merId'] ?? ($input['mer_id'] ?? 0),
                'keyword' => $input['keyword'] ?? '',
            ];
            $data = $repo->list($where, (int)$page, (int)$limit, ['role' => 'platform']);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/exception/lst');
        }
    }

    /** 平台判责/赔付/结案/解冻（写 eb_msd_operation_log） */
    public function resolve()
    {
        try {
            app()->make(LogisticsConfigService::class)->requireEnabled();
            $input = $this->request->param();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $admin = $auth->adminIdentity();
            /** @var LogisticsExceptionRepository $repo */
            $repo = app()->make(LogisticsExceptionRepository::class);

            $exceptionNo = trim((string)($input['exceptionNo'] ?? ($input['exception_no'] ?? '')));
            if ($exceptionNo === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 exceptionNo', ['field' => 'exceptionNo']);
            }
            $res = $repo->resolve($exceptionNo, [
                'resolution' => $input['resolution'] ?? '',
                'responsible' => $input['responsible'] ?? '',
                'remark' => $input['remark'] ?? '',
                'compensationAmount' => $input['compensationAmount'] ?? ($input['compensation_amount'] ?? null),
                'claimAmount' => $input['claimAmount'] ?? ($input['claim_amount'] ?? null),
                'close' => $input['close'] ?? 0,
            ], [
                'role' => 'platform',
                'admin_id' => (int)($admin['admin_id'] ?? 0),
                'account' => (string)($admin['account'] ?? ''),
                'name' => (string)($admin['account'] ?? '平台运营'),
            ]);
            $savedRow = $res['exception'] ?? null;
            unset($res['exception']);
            // 写处置节点（node=exception, op=resolve；批次级不写）
            if ($savedRow && (string)($savedRow['order_sn'] ?? '') !== '') {
                try {
                    app()->make(LogisticsStateService::class)->onExceptionResolved((string)$savedRow['order_sn'], [
                        'exception' => $savedRow,
                        'actor' => ['role' => 'platform', 'uid' => (int)($admin['admin_id'] ?? 0), 'operator_no' => (string)($admin['account'] ?? ''), 'name' => (string)($admin['account'] ?? '平台运营'), 'org' => '平台运营'],
                    ]);
                } catch (\Throwable $e) {
                }
            }
            // 操作日志
            try {
                app()->make(OperationLogRepository::class)->record(
                    (int)($admin['admin_id'] ?? 0),
                    (string)($admin['account'] ?? ''),
                    'logistics_exception',
                    'resolve',
                    0,
                    '异常处置 ' . $exceptionNo . ' resolution=' . (string)($res['resolution'] ?? '') . ' responsible=' . (string)($res['responsible'] ?? '') . ' status=' . (int)($res['status'] ?? 0) . ' settleFrozen=' . (int)($res['settleFrozen'] ?? 0) . ' comp=' . (float)($res['compensationAmount'] ?? 0),
                    ['exceptionNo' => $exceptionNo, 'resolution' => $res['resolution'] ?? '', 'responsible' => $res['responsible'] ?? '', 'status' => $res['status'] ?? 0, 'settleFrozen' => $res['settleFrozen'] ?? 0, 'unfreezeAt' => $res['unfreezeAt'] ?? null]
                );
            } catch (\Throwable $e) {
            }
            return LogisticsResponse::ok($res);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sys/exception/resolve');
        }
    }
}
