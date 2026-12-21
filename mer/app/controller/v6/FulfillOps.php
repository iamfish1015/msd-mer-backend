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

class FulfillOps extends BaseController
{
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
