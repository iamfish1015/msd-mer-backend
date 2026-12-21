<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 履约域「按批次派单」控制器（assign-batch · 2026-12-19）
// +----------------------------------------------------------------------
// | 5 条接口（全部在 v6/api 平台需登录分组；权限码由路由 option['_perm'] 声明）：
// |   GET  fulfill/batch/list      fulfill.board.view              批次列表（状态/商户/日期/派单态筛选）
// |   GET  fulfill/batch/detail    fulfill.board.view              批次内订单明细（买家脱敏/地址到区/已派）
// |   POST fulfill/batch/group     fulfill.board.view              勾选订单 → 按批次自动归组（只读语义）
// |   POST fulfill/batch/assign    fulfill.batch.edit|fulfill.delivery.config   整批派单（幂等+事务+审计）
// |   POST fulfill/batch/unassign  fulfill.batch.edit|fulfill.delivery.config   撤回派单（服务内再判仅超管）
// |
// | 说明：
// |   - 写接口统一走 V6WriteSupport::run()（X-Idempotency-Key 幂等账本 + 统一错误信封）；
// |     事务/审计由 V6FulfillBatchService 内部完成（审计 must=true，写失败即回滚）。
// |   - 不新建路由文件、不改 route/v6.php 既有行；路由追加片段见 03-be补丁/route-append-fulfill-batch.txt。
// |   - 未预期异常不回堆栈/路径/凭据，统一 500 信封。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6FulfillBatchService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;

class FulfillBatch extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    // ==================================================================
    // 1) GET fulfill/batch/list
    // ==================================================================

    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $params = [
            'page' => $page,
            'pageSize' => $pageSize,
            'status' => trim((string)$this->request->param('status', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'date' => trim((string)$this->request->param('date', '')),
            'date_from' => trim((string)$this->request->param('date_from', '')),
            'date_to' => trim((string)$this->request->param('date_to', '')),
            'session' => trim((string)$this->request->param('session', '')),
            'station_code' => trim((string)$this->request->param('station_code', '')),
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'assign_status' => trim((string)$this->request->param('assign_status', '')),
        ];
        /** @var V6FulfillBatchService $svc */
        $svc = app()->make(V6FulfillBatchService::class);
        try {
            $res = $svc->batchList($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/batch/list', $e);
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
    // 2) GET fulfill/batch/detail
    // ==================================================================

    public function detail()
    {
        $params = [
            'batch_no' => trim((string)$this->request->param('batch_no', '')),
        ];
        /** @var V6FulfillBatchService $svc */
        $svc = app()->make(V6FulfillBatchService::class);
        try {
            $res = $svc->batchDetail($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/batch/detail', $e);
        }
        if (isset($res['error'])) {
            return V6Support::err(400, 'PARAM_INVALID', (string)($res['error']['msg'] ?? '参数错误'), [
                'field' => (string)($res['error']['field'] ?? ''),
            ]);
        }
        if (!empty($res['not_found'])) {
            return V6Support::err(404, 'BATCH_NOT_FOUND', '配送批次不存在，请刷新批次列表后重试', [
                'batch_no' => $params['batch_no'],
            ]);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    // ==================================================================
    // 3) POST fulfill/batch/group（只读语义：只归组，不写库）
    // ==================================================================

    /**
     * GET fulfill/batch/staff-options
     * 辅助读：可派配送员候选（返回 staff_id 口径；避免前端把操作员ID当人员ID）。
     */
    public function staffOptions()
    {
        $params = [
            'keyword' => trim((string)$this->request->param('keyword', '')),
            'station_code' => trim((string)$this->request->param('station_code', '')),
            'only_available' => (int)$this->request->param('only_available', 0),
        ];
        /** @var V6FulfillBatchService $svc */
        $svc = app()->make(V6FulfillBatchService::class);
        try {
            $res = $svc->staffOptions($params);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/batch/staff-options', $e);
        }
        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'degraded_detail' => (object)($res['degraded_detail'] ?? []),
        ]);
    }

    public function group()
    {
        $raw = $this->request->param('order_sns', null);
        /** @var V6FulfillBatchService $svc */
        $svc = app()->make(V6FulfillBatchService::class);
        try {
            $res = $svc->groupByBatch(['order_sns' => $raw]);
        } catch (\Throwable $e) {
            return $this->internalError('fulfill/batch/group', $e);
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
    // 4) POST fulfill/batch/assign（整批派单）
    // ==================================================================

    public function assign()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'batch_no' => trim((string)$this->request->param('batch_no', '')),
            'staff_id' => (int)$this->request->param('staff_id', 0),
            'remark' => trim((string)$this->request->param('remark', '')),
            'force' => $this->request->param('force', 0),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('fulfill.batch.assign', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6FulfillBatchService $svc */
            $svc = app()->make(V6FulfillBatchService::class);
            return $svc->assign($params, $admin, $adminId);
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 5) POST fulfill/batch/unassign（撤回派单，仅超管）
    // ==================================================================

    public function unassign()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();
        $params = [
            'batch_no' => trim((string)$this->request->param('batch_no', '')),
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];

        $res = V6WriteSupport::run('fulfill.batch.unassign', 'platform', $params, $meta, function () use ($params, $admin, $adminId) {
            /** @var V6FulfillBatchService $svc */
            $svc = app()->make(V6FulfillBatchService::class);
            return $svc->unassign($params, $admin, $adminId);
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    // ==================================================================
    // 未预期异常：不回堆栈/路径/凭据
    // ==================================================================

    private function internalError(string $where, \Throwable $e)
    {
        try {
            \think\facade\Log::error('[v6fulfillbatch] ' . $where . ' uncaught: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } catch (\Throwable $ignore) {
        }
        return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试或联系平台', ['where' => $where]);
    }
}
