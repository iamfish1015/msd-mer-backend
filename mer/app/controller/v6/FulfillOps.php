<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约与配送域（D 域）控制器 · W2-be-fulfill
// +----------------------------------------------------------------------
// | 10 组接口（平台 /v6/api，全部经 V6PlatformAuthMiddleware 鉴权 + 路由 _perm 权限码）：
// |   GET  fulfill/board              fulfill.board.view        总览（KPI + 剩余时长分布）
// |   GET  fulfill/order/list         fulfill.board.view        同城订单列表（6 Tab + 剩余时长）
// |   GET  fulfill/track              fulfill.board.view        单笔跟踪（时间轴/配送员/冷链/异常）
// |   GET  fulfill/track/map          fulfill.board.view        地图总览（在途位置点）
// |   GET  fulfill/print/list         fulfill.print             打单中心（面单/拣货/交接/回单）
// |   GET  fulfill/courier/list       fulfill.delivery.config   配送员列表（0 行也正常空态）
// |   POST fulfill/courier/save       fulfill.delivery.config   新增/编辑配送员（幂等+审计+事务）
// |   GET  fulfill/shift/config       fulfill.board.view        截单与班次配置（只读）
// |   GET  fulfill/area/config        fulfill.delivery.config   配送区域与运费配置（只读）
// |   POST fulfill/exception/handle   fulfill.exception.handle  异常指派/处理/关闭（幂等+审计+事务）
// |
// | 说明：
// |   - fulfill/board 的主路由由 W1-be-read patch 提供（v6.Fulfill/board）；本控制器的 board
// |     方法是**同结构兜底**（见 route-append-fulfill.txt 第 1 行默认注释），二者不双注册。
// |   - 本控制器不写任何老 /admin 链路，不改 route/v6.php（路由行由 lead 合并）。
// |   - 写接口全部走 V6WriteSupport::run()（幂等账本 + 审计 + 事务），只引用不改 v6write 目录。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\repositories\meishida\LogisticsExceptionRepository;
use app\common\services\meishida\AuditCodes;
use app\common\services\v6\V6FulfillConfigReadService;
use app\common\services\v6\V6FulfillCourierService;
use app\common\services\v6\V6FulfillExceptionService;
use app\common\services\v6\V6FulfillHelper;
use app\common\services\v6\V6FulfillOverviewService;
use app\common\services\v6\V6FulfillPrintCenterService;
use app\common\services\v6\V6FulfillTrackingService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class FulfillOps extends BaseController
{
    private const BATCH_MAX = 50;

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    // ==================================================================
    // 1) GET fulfill/board
    // ==================================================================

    public function board()
    {
        $params = [
            'date' => trim((string)$this->request->param('date', '')),
            'session' => trim((string)$this->request->param('session', '')),
            'station' => trim((string)$this->request->param('station', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
        ];
        /** @var V6FulfillOverviewService $svc */
        $svc = app()->make(V6FulfillOverviewService::class);
        try {
            $res = $svc->board($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/board', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
            'took_ms' => $res['took_ms'] ?? null,
        ]);
    }

    // ==================================================================
    // 2) GET fulfill/order/list
    // ==================================================================

    public function orderList()
    {
        $params = [
            'tab' => trim((string)$this->request->param('tab', 'all')),
            'status' => trim((string)$this->request->param('status', '')),
            'date' => trim((string)$this->request->param('date', '')),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'station' => trim((string)$this->request->param('station', '')),
            'session' => trim((string)$this->request->param('session', '')),
            'sort' => trim((string)$this->request->param('sort', '')),
            'order' => trim((string)$this->request->param('order', '')),
        ];
        /** @var V6FulfillTrackingService $svc */
        $svc = app()->make(V6FulfillTrackingService::class);
        try {
            $res = $svc->orders($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/order/list', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 3) GET fulfill/track
    // ==================================================================

    public function track()
    {
        $params = [
            'order_id' => (int)$this->request->param('order_id', 0),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
        ];
        /** @var V6FulfillTrackingService $svc */
        $svc = app()->make(V6FulfillTrackingService::class);
        try {
            $res = $svc->track($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/track', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'NOT_FOUND', '订单不存在或已删除', [
                'order_id' => $params['order_id'] > 0 ? $params['order_id'] : null,
                'order_sn' => $params['order_sn'] !== '' ? $params['order_sn'] : null,
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 4) GET fulfill/track/map
    // ==================================================================

    public function trackMap()
    {
        $params = [
            'date' => trim((string)$this->request->param('date', '')),
            'session' => trim((string)$this->request->param('session', '')),
            'station' => trim((string)$this->request->param('station', '')),
            'status' => trim((string)$this->request->param('status', '')),
            'limit' => (int)$this->request->param('limit', 0),
        ];
        /** @var V6FulfillTrackingService $svc */
        $svc = app()->make(V6FulfillTrackingService::class);
        try {
            $res = $svc->map($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/track/map', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 5) GET fulfill/print/list
    // ==================================================================

    public function printList()
    {
        $params = [
            'tab' => trim((string)$this->request->param('tab', 'label')),
            'batch_no' => trim((string)$this->request->param('batch_no', '')),
            'date' => trim((string)$this->request->param('date', '')),
            'status' => trim((string)$this->request->param('status', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
        ];
        /** @var V6FulfillPrintCenterService $svc */
        $svc = app()->make(V6FulfillPrintCenterService::class);
        try {
            $res = $svc->printList($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/print/list', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 6) GET fulfill/courier/list
    // ==================================================================

    public function courierList()
    {
        $params = [
            'role' => trim((string)$this->request->param('role', 'courier')),
            'status' => $this->request->param('status', ''),
            'station_code' => trim((string)$this->request->param('station_code', '')),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'date' => trim((string)$this->request->param('date', '')),
        ];
        /** @var V6FulfillCourierService $svc */
        $svc = app()->make(V6FulfillCourierService::class);
        try {
            $res = $svc->list($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/courier/list', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 7) POST fulfill/courier/save
    // ==================================================================

    public function courierSave()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'courier_id' => (int)$this->request->param('courier_id', 0),
            'name' => trim((string)$this->request->param('name', '')),
            'phone' => trim((string)$this->request->param('phone', '')),
            'status' => (string)$this->request->param('status', '1'),
            'station_code' => trim((string)$this->request->param('station_code', '')),
            'route_line' => trim((string)$this->request->param('route_line', '')),
            'org' => trim((string)$this->request->param('org', '')),
            'operator_no' => trim((string)$this->request->param('operator_no', '')),
            'pin' => trim((string)$this->request->param('pin', '')),
            'uid' => (int)$this->request->param('uid', 0),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];
        $res = V6WriteSupport::run('fulfill.courier.save', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6FulfillCourierService $svc */
            $svc = app()->make(V6FulfillCourierService::class);
            return $svc->save($params, $admin, $adminId);
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 8) GET fulfill/shift/config
    // ==================================================================

    public function shiftConfig()
    {
        /** @var V6FulfillConfigReadService $svc */
        $svc = app()->make(V6FulfillConfigReadService::class);
        try {
            $res = $svc->shiftConfig();
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/shift/config', $e);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 9) GET fulfill/area/config
    // ==================================================================

    public function areaConfig()
    {
        $params = [
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'city_name' => trim((string)$this->request->param('city_name', '')),
            'status' => $this->request->param('status', ''),
        ];
        /** @var V6FulfillConfigReadService $svc */
        $svc = app()->make(V6FulfillConfigReadService::class);
        try {
            $res = $svc->areaConfig($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/area/config', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 10) POST fulfill/exception/handle
    // ==================================================================

    public function exceptionHandle()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'action' => trim((string)$this->request->param('action', '')),
            'exception_no' => trim((string)$this->request->param('exception_no', '')),
            'exception_id' => (int)$this->request->param('exception_id', 0),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
            'type' => trim((string)$this->request->param('type', '')),
            'resolution' => trim((string)$this->request->param('resolution', '')),
            'responsible' => trim((string)$this->request->param('responsible', '')),
            'remark' => trim((string)$this->request->param('remark', '')),
            'compensation_amount' => $this->request->param('compensation_amount', null),
            'claim_amount' => $this->request->param('claim_amount', null),
            'close' => (int)$this->request->param('close', 0),
            'assignee_operator_no' => trim((string)$this->request->param('assignee_operator_no', '')),
            'assignee_courier_id' => (int)$this->request->param('assignee_courier_id', 0),
            'assignee_uid' => (int)$this->request->param('assignee_uid', 0),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];
        $res = V6WriteSupport::run('fulfill.exception.handle', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6FulfillExceptionService $svc */
            $svc = app()->make(V6FulfillExceptionService::class);
            return $svc->handle($params, $admin, $adminId);
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 11) GET fulfill/exception/list —— 配送异常分页列表（真实异常表）
    // ==================================================================

    public function exceptionList()
    {
        $page = max(1, (int)$this->request->param('page', 1));
        $pageSize = min(100, max(1, (int)$this->request->param('pageSize', 20)));
        $where = [
            'status' => (string)$this->request->param('status', ''),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'order_sn' => trim((string)$this->request->param('order_sn', '')),
            'type' => trim((string)$this->request->param('type', '')),
        ];
        try {
            /** @var LogisticsExceptionRepository $repo */
            $repo = app()->make(LogisticsExceptionRepository::class);
            $res = $repo->list($where, $page, $pageSize, ['role' => 'platform']);
            $list = [];
            foreach ((array)($res['list'] ?? []) as $r) {
                $list[] = [
                    'id' => (int)($r['exceptionId'] ?? 0),
                    'no' => (string)($r['exceptionNo'] ?? ''),
                    'orderSn' => (string)($r['orderSn'] ?? ''),
                    'batchNo' => (string)($r['batchNo'] ?? ''),
                    'type' => (string)($r['type'] ?? ''),
                    'typeText' => (string)($r['typeText'] ?? ''),
                    'status' => (int)($r['status'] ?? 0),
                    'statusText' => (string)($r['statusText'] ?? ''),
                    'responsible' => (string)($r['responsible'] ?? ''),
                    'responsibleText' => (string)($r['responsibleText'] ?? ''),
                    'description' => (string)($r['description'] ?? ''),
                    'reportedAt' => (string)($r['reportedAt'] ?? ''),
                    'handledAt' => $r['handledAt'] ?? null,
                    'closedAt' => $r['closedAt'] ?? null,
                    'resolutionRemark' => (string)($r['resolutionRemark'] ?? ''),
                    'compensationAmount' => $r['compensationAmount'] ?? null,
                ];
            }
            return V6Support::ok([
                'list' => $list,
                'total' => (int)($res['count'] ?? count($list)),
                'page' => $page,
                'pageSize' => $pageSize,
            ]);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/exception/list', $e);
        }
    }

    // ==================================================================
    // 12) POST fulfill/exception/handle/batch —— 批量处置异常（逐条）
    // ==================================================================

    public function exceptionHandleBatch()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();

        $raw = $this->request->param('ids', []);
        if (!is_array($raw)) {
            $raw = preg_split('/[\s,]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        }
        $nos = [];
        foreach ((array)$raw as $v) {
            $s = trim((string)$v);
            if ($s !== '' && !in_array($s, $nos, true)) $nos[] = $s;
        }
        if (!$nos) {
            return V6Support::err(400, 'PARAM_INVALID', '请选择要处置的异常单', ['field' => 'ids']);
        }
        if (count($nos) > self::BATCH_MAX) {
            return V6Support::err(400, 'BATCH_TOO_LARGE', '单次最多处理 ' . self::BATCH_MAX . ' 条异常，请分批处理', [
                'limit' => self::BATCH_MAX, 'count' => count($nos),
            ]);
        }
        $action = trim((string)$this->request->param('action', 'handle'));
        if (!in_array($action, ['assign', 'handle', 'close'], true)) {
            return V6Support::err(400, 'PARAM_INVALID', 'action 只支持 assign / handle / close', ['field' => 'action']);
        }
        $base = [
            'action' => $action,
            'resolution' => trim((string)$this->request->param('resolution', '')),
            'responsible' => trim((string)$this->request->param('responsible', '')),
            'remark' => trim((string)$this->request->param('remark', '')),
            'compensation_amount' => $this->request->param('compensation_amount', null),
            'assignee_courier_id' => (int)$this->request->param('assignee_courier_id', 0),
        ];
        if ($action === 'assign' && $base['assignee_courier_id'] <= 0) {
            return V6Support::err(400, 'PARAM_INVALID', '指派必须选择配送员', ['field' => 'assignee_courier_id']);
        }
        if (in_array($action, ['handle', 'close'], true) && mb_strlen($base['resolution'], 'UTF-8') < 4) {
            return V6Support::err(400, 'PARAM_INVALID', '处置说明至少 4 个字', ['field' => 'resolution', 'min_length' => 4]);
        }

        $clientKey = trim((string)$this->request->header('x-idempotency-key', ''));
        if ($clientKey === '') $clientKey = trim((string)$this->request->param('request_id', ''));
        $batchKey = 'eh-' . substr(md5($clientKey !== '' ? $clientKey : uniqid('', true)), 0, 14);
        $origHeaders = $this->request->header();
        if (!is_array($origHeaders)) $origHeaders = [];

        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];
        $idemParams = array_merge($base, ['ids' => $nos]);
        $res = V6WriteSupport::run('fulfill.exception.handle.batch', 'platform', $idemParams, $meta, function () use ($nos, $base, $admin, $adminId, $batchKey, $origHeaders) {
            /** @var V6FulfillExceptionService $svc */
            $svc = app()->make(V6FulfillExceptionService::class);
            $results = [];
            $success = 0;
            $failed = 0;
            try {
                foreach ($nos as $no) {
                    // 每条独立幂等键：同批重试同一异常单不会重复处置
                    $this->request->withHeader(array_merge($origHeaders, ['x-idempotency-key' => $batchKey . '-' . $no]));
                    try {
                        $r = $svc->handle(array_merge($base, ['exception_no' => $no]), $admin, $adminId);
                        $success++;
                        $results[] = [
                            'no' => $no, 'ok' => true, 'code' => 'OK',
                            'message' => $base['action'] === 'close' ? '已关闭' : ($base['action'] === 'assign' ? '已指派' : '已处理'),
                            'order_sn' => (string)($r['data']['order_sn'] ?? ''),
                        ];
                    } catch (\app\common\services\v6write\V6WriteException $e) {
                        $failed++;
                        $results[] = ['no' => $no, 'ok' => false, 'code' => $e->getErrorCode(), 'message' => $e->getMessage()];
                    } catch (\Throwable $e) {
                        $failed++;
                        $results[] = ['no' => $no, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                    }
                }
            } finally {
                $this->request->withHeader($origHeaders);
            }
            return ['data' => [
                'total' => count($nos),
                'success' => $success,
                'failed' => $failed,
                'action' => $base['action'],
                'results' => $results,
                'message' => '已处理 ' . $success . ' 条' . ($failed > 0 ? '，' . $failed . ' 条未处理' : ''),
            ]];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 13) POST fulfill/urge/batch —— 批量催单（留痕 + 审计）
    // ==================================================================

    public function urgeBatch()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $raw = $this->request->param('order_sns', $this->request->param('ids', []));
        if (!is_array($raw)) {
            $raw = preg_split('/[\s,]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        }
        $sns = [];
        foreach ((array)$raw as $v) {
            $s = trim((string)$v);
            if ($s !== '' && !in_array($s, $sns, true)) $sns[] = $s;
        }
        if (!$sns) {
            return V6Support::err(400, 'PARAM_INVALID', '请选择要催单的订单', ['field' => 'order_sns']);
        }
        if (count($sns) > self::BATCH_MAX) {
            return V6Support::err(400, 'BATCH_TOO_LARGE', '单次最多催办 ' . self::BATCH_MAX . ' 单，请分批处理', [
                'limit' => self::BATCH_MAX, 'count' => count($sns),
            ]);
        }
        $remark = V6WriteSupport::cut(trim((string)$this->request->param('remark', '')), 200);
        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $reqMeta = V6WriteSupport::requestMeta();
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('fulfill.urge.batch', 'platform', ['order_sns' => $sns, 'remark' => $remark], $meta, function () use ($sns, $remark, $operator, $reqMeta, $adminId) {
            $results = [];
            $success = 0;
            $failed = 0;
            foreach ($sns as $sn) {
                try {
                    $o = Db::name('store_order')->where('order_sn', $sn)->where('is_del', 0)
                        ->field('order_id,order_sn,status,paid')->find();
                    if (!$o) {
                        $failed++;
                        $results[] = ['order_sn' => $sn, 'ok' => false, 'code' => 'ORDER_NOT_FOUND', 'message' => '订单不存在或已删除'];
                        continue;
                    }
                    if ((int)($o['paid'] ?? 0) !== 1 || !in_array((int)($o['status'] ?? 0), [1, 2], true)) {
                        $failed++;
                        $results[] = ['order_sn' => $sn, 'ok' => false, 'code' => 'ORDER_NOT_URGEABLE', 'message' => '该订单不在配送流程中，无需催单'];
                        continue;
                    }
                    V6WriteSupport::audit(
                        'fulfill.urge',
                        [
                            'target' => ['type' => 'order', 'id' => (int)$o['order_id'], 'sn' => $sn],
                            'before' => [],
                            'after' => ['urged_by' => $adminId, 'urged_at' => V6WriteSupport::now(), 'remark' => $remark],
                            'merchant_id' => 0,
                            'remark' => '催单留痕' . ($remark !== '' ? '：' . $remark : ''),
                        ],
                        array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]),
                        ['domain' => 'fulfill', 'module' => 'fulfill', 'action' => 'urge'],
                        true // 2026-12-27 评审修复：催单唯一留痕必须写成功，失败则该单按失败返回
                    );
                    $success++;
                    $results[] = ['order_sn' => $sn, 'ok' => true, 'code' => 'OK', 'message' => '已记录催单'];
                } catch (\Throwable $e) {
                    $failed++;
                    $results[] = ['order_sn' => $sn, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                }
            }
            return ['data' => [
                'total' => count($sns),
                'success' => $success,
                'failed' => $failed,
                'results' => $results,
                'push_available' => false,
                'notice' => '当前系统未接入骑手端消息推送：催单只做系统内留痕，紧急情况请电话联系配送站',
                'message' => '已记录催单 ' . $success . ' 单' . ($failed > 0 ? '，' . $failed . ' 单未成功' : ''),
            ]];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 未预期异常：不回堆栈/路径/凭据给前端（统一 500 信封）
    // ==================================================================

    private function internalError(string $where, \Throwable $e)
    {
        try {
            \think\facade\Log::error('[v6fulfill] ' . $where . ' uncaught: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } catch (\Throwable $ignore) {
        }
        return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试或联系平台', ['where' => $where]);
    }
}
