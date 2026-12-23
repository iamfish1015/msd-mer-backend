<?php
// +----------------------------------------------------------------------
// | 每食达 B3：异常登记/列表/处置（B7）
// | OWNER: b3-be-flow-b
// | 路由：POST /api/meishida/logistics/exception/create
// |       GET  /api/meishida/logistics/exception/list
// |       POST /api/meishida/logistics/exception/resolve
// | 说明：
// |   - create：全角色（数据范围内）；同 order+type 未结案去重（200 + dup:true）；temp 必带测温且超标；
// |             reject 必带照片；overdue 强制 settle_frozen=0；批次级允许 orderSn='' + batchNo（操作员/平台）。
// |   - list  ：按角色数据范围（buyer 本人 / merchant 本商户 / 仓·网点本站 / platform 全量）。
// |   - resolve：platform/warehouse（仓操作员限本站/本人上报）；终态不可重复；close=1 结案解冻。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\LogisticsExceptionRepository;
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

    /** 登记异常（全角色；同 order+type 未结案去重；temp 必带测温；overdue 强制 settle_frozen=0） */
    public function create()
    {
        try {
            app()->make(LogisticsConfigService::class)->requireEnabled();
            $input = $this->request->param();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            /** @var LogisticsExceptionRepository $repo */
            $repo = app()->make(LogisticsExceptionRepository::class);

            $orderSn = trim((string)($input['orderSn'] ?? ($input['order_sn'] ?? '')));
            $batchNo = trim((string)($input['batchNo'] ?? ($input['batch_no'] ?? '')));
            $type = trim((string)($input['type'] ?? ''));
            if ($type === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '异常类型 type 必填（temp/shortage/reject/overdue/damaged/wrong_item/other）', ['field' => 'type']);
            }

            $opNo = trim((string)$this->request->header('x-operator-no', ''));
            $reporterUid = 0;
            $reporterNo = '';
            $reporterRole = '';
            $reporterName = '';
            $reporterOrg = '';

            if ($opNo !== '') {
                // 仓/网点/平台操作员
                $op = $auth->operator([]);
                $reporterUid = (int)$op['uid'];
                $reporterNo = (string)$op['operator_no'];
                $reporterRole = (string)$op['role'];
                $reporterName = (string)$op['name'];
                $reporterOrg = (string)($op['org'] ?? '');
                if ($orderSn !== '') {
                    $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
                    if (!$order) {
                        throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
                    }
                    if (in_array($reporterRole, ['warehouse', 'courier'], true)) {
                        $this->assertOperatorOrderScope($op, $order);
                    }
                } else {
                    if ($batchNo === '') {
                        throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '登记异常需提供 orderSn 或 batchNo');
                    }
                    if (in_array($reporterRole, ['warehouse', 'courier'], true)) {
                        $b = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
                        if ($b) {
                            $opStation = trim((string)($op['station_code'] ?? ''));
                            $bStation = trim((string)($b['station_code'] ?? ''));
                            if ($opStation !== '' && $bStation !== '' && $opStation !== $bStation) {
                                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权登记其他站区批次异常', ['batchNo' => $batchNo]);
                            }
                        }
                    }
                }
            } else {
                // 登录用户（买家 / 商户员工）
                $uid = $auth->tokenUid();
                if ($uid <= 0) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '请先登录');
                }
                if ($orderSn === '') {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '批次级异常需由仓/网点操作员或平台登记');
                }
                $order = Db::name('store_order')->where('order_sn', $orderSn)->find();
                if (!$order) {
                    throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
                }
                if ((int)$order['uid'] === $uid) {
                    $reporterUid = $uid;
                    $reporterNo = 'buyer:' . $uid;
                    $reporterRole = 'buyer';
                    $reporterName = (string)($order['real_name'] ?? '买家');
                } else {
                    $staff = Db::name('meishida_merchant_staff')->where('uid', $uid)
                        ->where('mer_id', (int)$order['mer_id'])->where('is_del', 0)->find();
                    if ($staff) {
                        // 商户员工登记异常需 order_write（只读业务员 403）
                        $auth->merchantStaff($uid, (int)$order['mer_id'], 'order_write');
                        $reporterUid = $uid;
                        $reporterNo = 'merchant:' . $uid;
                        $reporterRole = 'merchant';
                        $reporterName = (string)($staff['real_name'] ?? ($staff['name'] ?? '商户员工'));
                    } else {
                        $anyStaff = (int)Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->count();
                        if ($anyStaff > 0) {
                            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能登记本品牌订单异常', ['orderSn' => $orderSn]);
                        }
                        throw new LogisticsException(LogisticsErrorCode::SIGN_NOT_OWNER, '只能登记本人订单异常', ['orderSn' => $orderSn]);
                    }
                }
            }

            $evidence = $input['evidence'] ?? [];
            if (is_string($evidence)) {
                $decoded = json_decode($evidence, true);
                $evidence = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($evidence)) $evidence = [];
            // 兼容顶层 photos/tempC/qtyExpected/qtyActual
            if (empty($evidence['photos']) && !empty($input['photos'])) $evidence['photos'] = $input['photos'];
            foreach (['tempC', 'tempZone', 'qtyExpected', 'qtyActual', 'diffQty'] as $k) {
                if (!isset($evidence[$k]) && isset($input[$k])) $evidence[$k] = $input[$k];
            }

            $settleFrozen = $type === 'overdue' ? 0 : 1;
            $res = $repo->create([
                'order_sn' => $orderSn,
                'batch_no' => $batchNo,
                'tag_no' => trim((string)($input['tagNo'] ?? ($input['tag_no'] ?? ''))),
                'node' => trim((string)($input['node'] ?? '')),
                'type' => $type,
                'severity' => (int)($input['severity'] ?? 1),
                'description' => (string)($input['description'] ?? ''),
                'evidence' => $evidence,
                'responsible' => trim((string)($input['responsible'] ?? '')),
                'settle_frozen' => $settleFrozen,
                'reporter_uid' => $reporterUid,
                'reporter_no' => $reporterNo,
                'reporter_role' => $reporterRole,
            ]);

            $excRow = $res['exception'] ?? null;
            $nodeId = 0;
            $notify = [];
            if (empty($res['dup']) && $excRow) {
                $actor = [
                    'role' => $reporterRole !== '' ? $reporterRole : 'platform',
                    'uid' => $reporterUid,
                    'operator_no' => $reporterNo,
                    'name' => $reporterName,
                    'org' => $reporterOrg,
                ];
                $onRes = app()->make(LogisticsStateService::class)->onException($orderSn, [
                    'exception' => $excRow,
                    'actor' => $actor,
                    'write_node' => $orderSn !== '',
                ]);
                $nodeId = (int)($onRes['nodeId'] ?? 0);
                $notify = $onRes['notified'] ?? [];
            }

            $data = [
                'exceptionId' => (int)($res['exceptionId'] ?? 0),
                'exceptionNo' => (string)($res['exceptionNo'] ?? ''),
                'orderSn' => $orderSn,
                'batchNo' => $batchNo,
                'type' => (string)($res['type'] ?? $type),
                'typeText' => (string)($res['typeText'] ?? ''),
                'status' => (int)($res['status'] ?? 0),
                'statusText' => (string)($res['statusText'] ?? '待处理'),
                'settleFrozen' => (int)($res['settleFrozen'] ?? 0),
                'responsible' => (string)($res['responsible'] ?? 'unknown'),
                'reportedAt' => (string)($res['reportedAt'] ?? ''),
                'responseDue' => (string)($res['responseDue'] ?? ''),
                'conclusionDue' => (string)($res['conclusionDue'] ?? ''),
                'dup' => (bool)($res['dup'] ?? false),
                'alreadyDone' => (bool)($res['dup'] ?? false),
                'nodeId' => $nodeId,
                'notify' => $notify,
            ];
            return LogisticsResponse::ok($data, !empty($res['dup']) ? '该订单同类型异常未结案，已返回既有异常单' : 'success');
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'exception/create');
        }
    }

    /** 异常列表（按角色数据范围；status/type/date/orderSn/batchNo/merId/keyword/page/limit） */
    public function lst()
    {
        try {
            $input = $this->request->param();
            [$page, $limit] = $this->getPage();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            /** @var LogisticsExceptionRepository $repo */
            $repo = app()->make(LogisticsExceptionRepository::class);

            $opNo = trim((string)$this->request->header('x-operator-no', ''));
            if ($opNo !== '') {
                $op = $auth->operator(['warehouse', 'courier', 'platform']);
                $scope = [
                    'role' => (string)$op['role'],
                    'station_code' => (string)($op['station_code'] ?? ''),
                    'uid' => (int)$op['uid'],
                ];
            } else {
                $uid = $auth->tokenUid();
                if ($uid <= 0) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '请先登录');
                }
                $merIds = Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->column('mer_id');
                $merIds = array_values(array_unique(array_map('intval', $merIds)));
                $paramMerId = (int)($input['merId'] ?? ($input['mer_id'] ?? 0));
                if ($merIds) {
                    $merId = ($paramMerId > 0 && in_array($paramMerId, $merIds, true)) ? $paramMerId : $merIds[0];
                    $scope = ['role' => 'merchant', 'mer_id' => $merId, 'uid' => $uid];
                } else {
                    $scope = ['role' => 'buyer', 'uid' => $uid];
                }
            }

            $where = [
                'status' => $input['status'] ?? '',
                'type' => $input['type'] ?? '',
                'date' => $input['date'] ?? '',
                'orderSn' => $input['orderSn'] ?? ($input['order_sn'] ?? ''),
                'batchNo' => $input['batchNo'] ?? ($input['batch_no'] ?? ''),
                'merId' => $input['merId'] ?? ($input['mer_id'] ?? 0),
                'keyword' => $input['keyword'] ?? '',
            ];
            $data = $repo->list($where, (int)$page, (int)$limit, $scope);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'exception/list');
        }
    }

    /** 异常处置（platform/warehouse；终态不可重复；结案解冻） */
    public function resolve()
    {
        try {
            app()->make(LogisticsConfigService::class)->requireEnabled();
            $input = $this->request->param();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            /** @var LogisticsExceptionRepository $repo */
            $repo = app()->make(LogisticsExceptionRepository::class);

            $exceptionNo = trim((string)($input['exceptionNo'] ?? ($input['exception_no'] ?? '')));
            if ($exceptionNo === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 exceptionNo', ['field' => 'exceptionNo']);
            }
            $opNo = trim((string)$this->request->header('x-operator-no', ''));
            if ($opNo === '') {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '仅平台/仓操作员可处置异常（仓/网点请带 X-Operator-No + X-Operator-Pin；平台请走 /sys 接口）');
            }
            $op = $auth->operator(['warehouse', 'platform']);
            $role = (string)$op['role'];
            $ex = $repo->findByNo($exceptionNo);
            if (!$ex) {
                throw new LogisticsException(LogisticsErrorCode::EXCEPTION_NOT_FOUND, '异常单不存在：' . $exceptionNo, ['exceptionNo' => $exceptionNo]);
            }
            // 仓操作员：仅本站批次/本人上报
            if ($role === 'warehouse') {
                $opStation = trim((string)($op['station_code'] ?? ''));
                $bStation = '';
                if (!empty($ex['batch_no'])) {
                    $b = Db::name('msd_logistics_batch')->where('batch_no', (string)$ex['batch_no'])->find();
                    $bStation = trim((string)($b['station_code'] ?? ''));
                }
                if ($opStation !== '' && $bStation !== '' && $opStation !== $bStation) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权处置其他站区异常', ['exceptionNo' => $exceptionNo]);
                }
                if (($bStation === '' || $opStation === '') && (string)($ex['reporter_role'] ?? '') === 'warehouse'
                    && (string)($ex['reporter_no'] ?? '') !== '' && (string)$ex['reporter_no'] !== (string)$op['operator_no']) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能处置本人上报或本站异常', ['exceptionNo' => $exceptionNo]);
                }
            }

            $res = $repo->resolve($exceptionNo, [
                'resolution' => $input['resolution'] ?? '',
                'responsible' => $input['responsible'] ?? '',
                'remark' => $input['remark'] ?? '',
                'compensationAmount' => $input['compensationAmount'] ?? ($input['compensation_amount'] ?? null),
                'claimAmount' => $input['claimAmount'] ?? ($input['claim_amount'] ?? null),
                'close' => $input['close'] ?? 0,
            ], [
                'role' => $role,
                'uid' => (int)$op['uid'],
                'operator_no' => (string)$op['operator_no'],
                'name' => (string)$op['name'],
                'account' => (string)$op['operator_no'],
            ]);

            $savedRow = $res['exception'] ?? null;
            unset($res['exception']);
            // 写处置节点（node=exception, op=resolve；批次级不写）
            if ($savedRow && (string)($savedRow['order_sn'] ?? '') !== '') {
                try {
                    app()->make(LogisticsStateService::class)->onExceptionResolved((string)$savedRow['order_sn'], [
                        'exception' => $savedRow,
                        'actor' => ['role' => $role, 'uid' => (int)$op['uid'], 'operator_no' => (string)$op['operator_no'], 'name' => (string)$op['name'], 'org' => (string)($op['org'] ?? '')],
                    ]);
                } catch (\Throwable $e) {
                }
            }
            return LogisticsResponse::ok($res);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'exception/resolve');
        }
    }

    /** 操作员订单范围校验：仓/网点操作员站区与订单批次站区一致（非空时）；无批次允许 */
    private function assertOperatorOrderScope(array $op, array $order): void
    {
        $opStation = trim((string)($op['station_code'] ?? ''));
        if ($opStation === '') return;
        $batchNo = (string)($order['logistics_batch_no'] ?? '');
        if ($batchNo === '') {
            $batchNo = (string)(Db::name('msd_logistics_tag')->where('order_sn', (string)$order['order_sn'])->where('tag_seq', 0)->value('batch_no') ?? '');
        }
        if ($batchNo === '') return;
        $b = Db::name('msd_logistics_batch')->where('batch_no', $batchNo)->find();
        $bStation = trim((string)($b['station_code'] ?? ''));
        if ($bStation !== '' && $bStation !== $opStation) {
            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '无权登记其他站区订单异常', ['orderSn' => (string)$order['order_sn']]);
        }
    }
}
