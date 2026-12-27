<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端「分润设置」接口（分润两线 · 自然单中间 50% 的分配）
// ----------------------------------------------------------------------
// 路由：route/m6-profit-assign.fragment.php（glob 升序先于 route/m6.php 载入）
// 权限码（复用商户端 CATALOG）：
//   读：profit.view
//   写：profit.line.edit（红线码：仅店主）
// 隔离：mer_id 只取会话（$this->request->merId()，由 V6MerchantAuthMiddleware 注入），
//       前端传的 mer_id 一律忽略。
// 写接口统一走 V6WriteSupport::run（X-Idempotency-Key 幂等 + 统一信封）。
// ----------------------------------------------------------------------
// GET  profit/assign/list                   我的分润设置列表（含 used_ratio / max_ratio:50）
// GET  profit/assign/roles                  启用角色（排除 platform / merchant）
// GET  profit/assign/candidates             候选对象搜索（手机号打码）
// POST profit/assign/create                 新建（search / auto / scan）
// POST profit/assign/update                 修改比例（待审核行直接改；生效行走 pending）
// POST profit/assign/stop                   停用（生效行待审核；未生效行直接撤回）
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\meishida\ProfitAssignService;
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

    /** GET /m6/api/profit/assign/list */
    public function lst()
    {
        $merId = $this->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        return $this->read('m6/profit/assign/list', $merId, function () use ($merId) {
            return $this->svc()->listForMerchant($merId);
        });
    }

    /** GET /m6/api/profit/assign/roles */
    public function roles()
    {
        $merId = $this->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        return $this->read('m6/profit/assign/roles', $merId, function () {
            return $this->svc()->roleList();
        });
    }

    /** GET /m6/api/profit/assign/candidates?role_key=&keyword=&limit= */
    public function candidates()
    {
        $merId = $this->merId();
        if ($merId <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $roleKey = trim((string)$this->request->param('role_key', ''));
        $keyword = trim((string)$this->request->param('keyword', ''));
        $limit = (int)$this->request->param('limit', 20);
        return $this->read('m6/profit/assign/candidates', $merId, function () use ($roleKey, $keyword, $limit) {
            return $this->svc()->searchCandidates($roleKey, $keyword, $limit);
        });
    }

    /** POST /m6/api/profit/assign/create {role_key, bind_mode, target_uid?, ratio} */
    public function create()
    {
        $params = [
            'role_key' => trim((string)$this->request->param('role_key', '')),
            'bind_mode' => trim((string)$this->request->param('bind_mode', '')),
            'target_uid' => (int)$this->request->param('target_uid', 0),
            'ratio' => $this->ratioParam(),
            'remark' => trim((string)$this->request->param('remark', '')),
        ];
        return $this->write('m6/profit/assign/create', 'profit/assign/create', 'create', $params, function (array $ctx) use ($params) {
            return $this->svc()->submitByMerchant(
                (int)$ctx['mer_id'],
                (int)$ctx['operator_id'],
                $params
            );
        });
    }

    /** POST /m6/api/profit/assign/update {id, ratio} */
    public function update()
    {
        $raw = $this->ratioParam();
        $params = [
            'id' => (int)$this->request->param('id', 0),
            'ratio' => $raw,
        ];
        return $this->write('m6/profit/assign/update', 'profit/assign/update', 'update', $params, function (array $ctx) use ($params) {
            $ratio = is_numeric($params['ratio']) ? (float)$params['ratio'] : 0.0;
            return $this->svc()->submitUpdate(
                (int)$ctx['mer_id'],
                (int)$ctx['operator_id'],
                (int)$params['id'],
                $ratio
            );
        });
    }

    /** POST /m6/api/profit/assign/stop {id} */
    public function stop()
    {
        $params = ['id' => (int)$this->request->param('id', 0)];
        return $this->write('m6/profit/assign/stop', 'profit/assign/stop', 'stop', $params, function (array $ctx) use ($params) {
            return $this->svc()->submitStop(
                (int)$ctx['mer_id'],
                (int)$ctx['operator_id'],
                (int)$params['id']
            );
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

    private function merId(): int
    {
        try {
            return (int)$this->request->merId();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 比例入参（避免数组/非标量进入服务层的 (string) 转换告警） */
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

    /** 商户操作人上下文（mer_id 只来自 token） */
    private function ctx(int $merId): array
    {
        $ctx = [];
        try {
            $ctx = (array)$this->request->v6Merchant();
        } catch (\Throwable $e) {
            $ctx = [];
        }
        $admin = (array)($ctx['admin'] ?? []);
        $adminId = (int)($admin['merchant_admin_id'] ?? 0);
        if ($adminId <= 0) {
            try {
                $adminId = (int)$this->request->adminId();
            } catch (\Throwable $e) {
                $adminId = 0;
            }
        }
        if (empty($admin)) {
            try {
                $admin = (array)$this->request->adminInfo();
            } catch (\Throwable $e) {
                $admin = [];
            }
        }
        return [
            'scope' => 'merchant',
            'operator_type' => 'merchant_admin',
            'operator_id' => $adminId,
            'admin' => $admin,
            'is_owner' => !empty($ctx['is_owner']),
            'role_name' => (string)($ctx['role_name'] ?? ''),
            'mer_id' => $merId,
        ];
    }

    /** 读接口统一收敛：ValidateException → 400；其余 → 500（不外泄堆栈） */
    private function read(string $api, int $merId, callable $fn)
    {
        try {
            $data = $fn();
        } catch (ValidateException $e) {
            return V6Support::err(400, 'PARAM_INVALID', $e->getMessage());
        } catch (\Throwable $e) {
            $this->trace($api, 500, $merId, ['err' => $e->getMessage()]);
            return V6Support::err(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }
        $this->trace($api, 200, $merId, []);
        return V6Support::ok($data);
    }

    /** 写统一通道：幂等 + 事务在服务层 + 统一信封；ValidateException → 400 PARAM_INVALID（消息即用户文案） */
    private function write(string $api, string $action, string $shortAction, array $params, callable $fn)
    {
        $merId = $this->merId();
        $ctx = $this->ctx($merId);
        if ($merId <= 0 || (int)$ctx['operator_id'] <= 0) {
            return V6Support::unauthorized('未登录或登录已过期');
        }
        $op = V6WriteSupport::merchantOperator($ctx);
        $meta = [
            'operator_type' => $op['type'],
            'operator_id' => (int)$op['id'],
            'mer_id' => (int)$ctx['mer_id'],
        ];
        $res = V6WriteSupport::run($action, 'merchant', $params, $meta, function () use ($fn, $ctx) {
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
        $this->trace($api, (int)($res['http'] ?? 200), $merId, [
            'action' => $shortAction,
            'replayed' => !empty($res['replayed']),
            'id' => $rowId,
        ]);
        return json($body, (int)($res['http'] ?? 200));
    }

    private function trace(string $api, int $http, int $merId, array $extra): void
    {
        try {
            Log::info('[m6profit.assign] ' . $api, array_merge([
                'http' => $http,
                'mer_id' => $merId,
                'at' => date('Y-m-d H:i:s'),
            ], $extra));
        } catch (\Throwable $e) {
            // 留痕失败不影响业务
        }
    }
}
