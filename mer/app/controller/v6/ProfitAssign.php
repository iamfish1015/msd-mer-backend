<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「分润设置审核」接口（分润两线 · 自然单中间 50% 的分配）
// ----------------------------------------------------------------------
// 路由：route/v6-profit-assign.fragment.php（独立 fragment，glob 升序先于 route/v6.php 载入）
// 权限码（复用现网 CATALOG）：
//   读：profit.view
//   写：审核（通过/驳回）profit.assign.audit；平台新建/停用 profit.rule.edit
// 写接口统一走 V6WriteSupport::run（X-Idempotency-Key 幂等 + 统一信封）。
// ----------------------------------------------------------------------
// GET  profit/assign/list?status=&mer_id=&page=&pageSize=   分页列表 + 待审核数
// GET  profit/assign/roles                                  启用角色
// GET  profit/assign/candidates?role_key=&keyword=          候选对象（手机号打码）
// POST profit/assign/create  {mer_id, role_key, bind_mode, target_uid?, ratio}  平台直建（search/auto 直接生效；scan 待扫码）
// POST profit/assign/audit   {id, approve:0|1, remark}      审核（通过 / 驳回；驳回 remark 必填）
// POST profit/assign/stop    {id}                           立即停用（status=4）
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\ProfitAssignService;
use app\common\services\v6\V6PlatformPermService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class ProfitAssign extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /v6/api/profit/assign/list?status=&mer_id=&page=&pageSize= */
    public function lst()
    {
        [$page, $pageSize] = V6Support::pageParams($this->request);
        $status = $this->request->param('status', '');
        if (!is_scalar($status)) {
            $status = '';
        }
        $filters = [
            'status' => trim((string)$status),
            'mer_id' => (int)$this->request->param('mer_id', 0),
        ];
        return $this->read('v6/profit/assign/list', function () use ($filters, $page, $pageSize) {
            return $this->svc()->listForPlatform($filters, $page, $pageSize);
        });
    }

    /** GET /v6/api/profit/assign/roles */
    public function roles()
    {
        return $this->read('v6/profit/assign/roles', function () {
            return $this->svc()->roleList();
        });
    }

    /** GET /v6/api/profit/assign/candidates?role_key=&keyword=&limit= */
    public function candidates()
    {
        $roleKey = trim((string)$this->request->param('role_key', ''));
        $keyword = trim((string)$this->request->param('keyword', ''));
        $limit = (int)$this->request->param('limit', 20);
        return $this->read('v6/profit/assign/candidates', function () use ($roleKey, $keyword, $limit) {
            return $this->svc()->searchCandidates($roleKey, $keyword, $limit);
        });
    }

    /** POST /v6/api/profit/assign/create {mer_id, role_key, bind_mode, target_uid?, ratio} */
    public function create()
    {
        $params = [
            'mer_id' => (int)$this->request->param('mer_id', 0),
            'role_key' => trim((string)$this->request->param('role_key', '')),
            'bind_mode' => trim((string)$this->request->param('bind_mode', '')),
            'target_uid' => (int)$this->request->param('target_uid', 0),
            'ratio' => $this->ratioParam(),
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        return $this->write('v6/profit/assign/create', 'profit/assign/create', 'create', $params, function (array $ctx) use ($params) {
            return $this->svc()->createByPlatform(
                (int)$params['mer_id'],
                (int)$ctx['operator_id'],
                $params
            );
        });
    }

    /** POST /v6/api/profit/assign/audit {id, approve:0|1, remark} */
    public function audit()
    {
        $approve = $this->approveParam();
        if ($approve < 0) {
            return V6Support::err(400, 'PARAM_INVALID', 'approve 只能是 0 或 1');
        }
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'approve' => $approve,
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        return $this->write('v6/profit/assign/audit', 'profit/assign/audit', 'audit', $params, function (array $ctx) use ($params) {
            return $this->svc()->audit(
                (int)$params['id'],
                (int)$params['approve'] === 1,
                (int)$ctx['operator_id'],
                (string)$params['remark']
            );
        });
    }

    /** POST /v6/api/profit/assign/stop {id} */
    public function stop()
    {
        $params = ['id' => (int)$this->request->param('id', 0)];
        return $this->write('v6/profit/assign/stop', 'profit/assign/stop', 'stop', $params, function (array $ctx) use ($params) {
            return $this->svc()->stopByPlatform((int)$params['id'], (int)$ctx['operator_id']);
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** @return ProfitAssignService */
    private function svc(): ProfitAssignService
    {
        return app()->make(ProfitAssignService::class);
    }

    private function ratioParam(): string
    {
        $raw = $this->request->param('ratio', '');
        if (is_bool($raw)) {
            return $raw ? '1' : '0';
        }
        if (!is_scalar($raw)) {
            return '';
        }
        return trim(str_replace('%', '', (string)$raw));
    }

    /** approve 入参：0|1（含 JSON true/false / "0" / "1"）；其它返回 -1 */
    private function approveParam(): int
    {
        $raw = $this->request->param('approve', null);
        if (is_bool($raw)) {
            return $raw ? 1 : 0;
        }
        if (is_int($raw) || is_float($raw)) {
            $n = (int)$raw;
            return ($n === 0 || $n === 1) && (float)$raw === (float)$n ? $n : -1;
        }
        if (is_string($raw)) {
            $s = trim($raw);
            if ($s === '0' || $s === '1') {
                return (int)$s;
            }
        }
        return -1;
    }

    private function ctx(): array
    {
        $admin = [];
        $adminId = 0;
        try {
            $admin = (array)$this->request->adminInfo();
            $adminId = (int)$this->request->adminId();
        } catch (\Throwable $e) {
            $admin = [];
            $adminId = 0;
        }
        return [
            'scope' => 'platform',
            'operator_id' => $adminId,
            'admin' => $admin,
            'is_super' => V6PlatformPermService::isSuper($admin),
            'mer_id' => 0,
        ];
    }

    /** 读接口统一收敛：ValidateException → 400；其余 → 500（不外泄堆栈） */
    private function read(string $api, callable $fn)
    {
        try {
            $data = $fn();
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        } catch (\Throwable $e) {
            try {
                Log::error('[v6profit.assign] ' . $api . ' uncaught: ' . $e->getMessage()
                    . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        $this->trace($api, 200, []);
        return V6Support::ok($data);
    }

    /** 写统一通道：幂等 + 统一信封；ValidateException → 400 PARAM_INVALID（消息即用户文案） */
    private function write(string $api, string $action, string $shortAction, array $params, callable $fn)
    {
        $ctx = $this->ctx();
        if ((int)$ctx['operator_id'] <= 0) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }
        $meta = [
            'operator_type' => 'platform_admin',
            'operator_id' => (int)$ctx['operator_id'],
            'mer_id' => 0,
        ];
        $res = V6WriteSupport::run($action, 'platform', $params, $meta, function () use ($fn, $ctx) {
            try {
                $r = $fn($ctx);
            } catch (ValidateException $e) {
                throw new V6WriteException(400, 'PARAM_INVALID', $e->getMessage());
            }
            return ['data' => $r];
        });
        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        $rowId = (isset($body['data']) && is_array($body['data'])) ? (int)($body['data']['id'] ?? 0) : 0;
        $this->trace($api, (int)($res['http'] ?? 200), [
            'action' => $shortAction,
            'replayed' => !empty($res['replayed']),
            'id' => $rowId,
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function trace(string $api, int $http, array $extra): void
    {
        try {
            $adminId = 0;
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
            Log::info('[v6profit.assign] ' . $api, array_merge([
                'http' => $http,
                'admin_id' => $adminId,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
